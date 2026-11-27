<?php

namespace Tests\Database;

use App\Http\Controllers\SalesInvoiceController;
use App\Models\CashflowAccount;
use App\Models\CashflowEntry;
use App\Models\Client;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceNote;
use App\Models\User;
use App\Services\CashflowLedger;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** IT-SALES-039/040: native DECIMAL, transactional reversal, and competing deletes. */
class MySqlSentSalesInvoiceMutationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32)), 'cache.default' => 'array',
            'session.driver' => 'array', 'hashing.bcrypt.rounds' => 4]);
        $db = DB::connection();
        if (! app()->environment('testing') || $db->getDriverName() !== 'mysql' || ! str_ends_with($db->getDatabaseName(), '_test')) {
            throw new \LogicException('Use only a disposable MySQL *_test database.');
        }
        $mode = (string) $db->selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        if (! str_contains($mode, 'STRICT_TRANS_TABLES') && ! str_contains($mode, 'STRICT_ALL_TABLES')) {
            throw new \LogicException('Strict MySQL SQL mode is required.');
        }
    }

    private function fixture(string $suffix): array
    {
        $user = User::create(['name' => 'Fixture accounts', 'email' => 'sent-'.$suffix.'@example.test',
            'password' => 'fixture', 'role' => 'admin', 'access_profile' => 'full']);
        $client = Client::create(['client_number' => 'SENT-'.$suffix, 'company_name' => 'Fixture customer']);
        $invoice = SalesInvoice::create(['invoice_number' => 'SENT-'.$suffix, 'invoice_type' => 'tax', 'status' => 'sent',
            'sent_at' => now(), 'invoice_date' => '2026-10-25', 'client_id' => $client->id,
            'client_company_name' => $client->company_name, 'currency' => 'INR', 'gst_type' => 'export',
            'subtotal' => 100, 'taxable_amount' => 100, 'total_amount' => 100, 'balance_amount' => 100]);
        $invoice->items()->create(['product_name' => 'Fixture item', 'quantity' => 1, 'unit' => 'pcs',
            'unit_price' => 100, 'gross_amount' => 100, 'taxable_amount' => 100, 'line_total' => 100]);
        $account = CashflowAccount::create(['account_name' => 'Fixture bank '.$suffix, 'currency' => 'INR', 'opening_balance' => 0]);
        $receipt = CashflowEntry::create(['entry_date' => '2026-10-25', 'particular' => 'Fixture receipt',
            'transaction_type' => 'credit', 'credit_amount' => 40, 'debit_amount' => 0, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $client->id, 'sales_invoice_id' => $invoice->id]);
        CashflowLedger::recalculateAccount($account->id);
        return [$user, $client, $invoice, $account, $receipt];
    }

    public function test_sent_edit_translates_note_and_receipt_then_deletion_posts_one_offset_on_mysql(): void
    {
        DB::beginTransaction();
        try {
            [$user, $client, $invoice, $account, $receipt] = $this->fixture(bin2hex(random_bytes(4)));
            $this->actingAs($user);
            $note = SalesInvoiceNote::create(['sales_invoice_id' => $invoice->id, 'number' => 'NOTE-'.$invoice->id,
                'kind' => 'credit', 'note_date' => '2026-10-25', 'reason' => 'Fixture', 'subtotal' => 10,
                'total' => 10, 'status' => 'issued']);
            $this->put(route('sales-invoices.update', $invoice), ['invoice_number' => $invoice->invoice_number,
                'invoice_type' => 'tax', 'status' => 'sent', 'client_id' => $client->id, 'invoice_date' => '2026-10-25',
                'currency' => 'USD', 'gst_type' => 'export', 'payment_reassignment_rate' => '0.01', 'amount_paid' => 0,
                'items' => [['id' => $invoice->items()->first()->id, 'product_name' => 'Fixture item', 'quantity' => 2,
                    'unit' => 'pcs', 'unit_price' => 100, 'gst_percent' => 0]],
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('0.100', DB::table('sales_invoice_notes')->where('id', $note->id)->value('applied_amount'));
            $this->assertSame('10.00', DB::table('sales_invoice_notes')->where('id', $note->id)->value('total'));
            $this->assertEqualsWithDelta(199.9, (float) SalesInvoice::whereKey($invoice->id)
                ->selectRaw(SalesInvoice::payableSql().' as due')->firstOrFail()->due, 0.0001);
            $this->assertEqualsWithDelta(199.5, $invoice->fresh()->balanceDue(), 0.0001);
            $this->delete(route('sales-invoices.destroy', $invoice))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseMissing('sales_invoices', ['id' => $invoice->id]);
            $this->assertSame(1, DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->count());
            $this->assertEqualsWithDelta(0, (float) $account->fresh()->current_balance, 0.0001);
            $this->assertEqualsWithDelta(40, (float) $receipt->fresh()->credit_amount, 0.0001);
        } finally {
            while (DB::transactionLevel() > 0) DB::rollBack();
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('expenseConversionModes')]
    public function test_expense_mirrors_remain_outside_customer_totals_and_conversion_on_mysql(string $mode): void
    {
        DB::beginTransaction();
        try {
            [$user, $client, $pi, $account, $receipt] = $this->fixture(bin2hex(random_bytes(4)));
            $this->actingAs($user);
            $pi->update(['invoice_type' => 'proforma', 'show_client_portal' => true]);
            $shipment = \App\Models\Shipment::create(['shipment_number' => 'EXP-MYSQL-'.$pi->id, 'identity_name' => 'Fixture shipment',
                'client_id' => $client->id, 'sales_invoice_id' => $pi->id]);
            $expense = CashflowEntry::create(['entry_date' => '2026-10-25', 'particular' => 'Freight',
                'transaction_type' => 'debit', 'debit_amount' => 25, 'currency' => 'INR', 'account_id' => $account->id,
                'client_id' => $client->id, 'sales_invoice_id' => $pi->id, 'accounting_status' => 'booked']);
            $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
                'amount' => 25, 'amount_in_inr' => 25, 'paid_account_id' => $account->id, 'cashflow_entry_id' => $expense->id]);
            $vendor = \App\Models\Vendor::create(['vendor_number' => 'EXP-MYSQL-'.$pi->id, 'vendor_name' => 'Fixture supplier']);
            $vendorExpense = CashflowEntry::create(['entry_date' => '2026-10-25', 'particular' => 'Vendor payment',
                'transaction_type' => 'debit', 'debit_amount' => 15, 'currency' => 'INR', 'account_id' => $account->id,
                'vendor_id' => $vendor->id, 'client_id' => $client->id, 'accounting_status' => 'booked']);
            \App\Models\VendorPaymentEntry::create(['vendor_id' => $vendor->id, 'cashflow_entry_id' => $vendorExpense->id,
                'transaction_date' => '2026-10-25', 'transaction_type' => 'debit', 'particular' => 'Vendor payment']);
            $allocation = $vendorExpense->allocations()->create(['sales_invoice_id' => $pi->id, 'amount' => 15,
                'document_amount' => 15, 'currency' => 'INR', 'document_currency' => 'INR']);
            CashflowLedger::recalculateAccount($account->id);
            $this->assertEqualsWithDelta(40, $pi->fresh()->receivedAmount(), 0.0001);
            $this->assertEqualsWithDelta(40, SalesInvoice::withReceived()->findOrFail($pi->id)->receivedAmount(), 0.0001);
            $this->assertEqualsWithDelta(40, (float) SalesInvoice::whereKey($pi->id)
                ->selectRaw(SalesInvoice::receivedSql().' as received')->firstOrFail()->received, 0.0001);
            $this->assertEqualsWithDelta(60, app(\App\Services\PartyStatement::class)->build('client', $client->id, null, null)['totals']['closing'], 0.0001);
            if ($mode === 'cash') {
                $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
                    'transfer_received' => 40])->assertSessionHasNoErrors();
                $child = SalesInvoice::where('source_proforma_id', $pi->id)->firstOrFail();
            } else {
                $this->post(route('sales-invoices.convert', $pi))->assertSessionHasNoErrors();
                $child = $pi->fresh()->convertedInvoice;
            }
            $this->assertEqualsWithDelta(40, $child->fresh()->receivedAmount(), 0.0001);
            $this->assertSame($child->id, (int) $receipt->fresh()->sales_invoice_id);
            $this->assertSame($pi->id, (int) $expense->fresh()->sales_invoice_id);
            $this->assertSame($pi->id, (int) $allocation->fresh()->sales_invoice_id);
            $this->assertSame($expense->id, (int) $cost->fresh()->cashflow_entry_id);
            $this->assertEqualsWithDelta(0, (float) $account->fresh()->current_balance, 0.0001);
        } finally {
            while (DB::transactionLevel() > 0) DB::rollBack();
        }
    }

    public static function expenseConversionModes(): array
    {
        return [['cash'], ['tax']];
    }

    public function test_overlapping_deletions_serialize_and_do_not_reverse_a_receipt_twice(): void
    {
        [$user, $client, $invoice, $account, $receipt] = $this->fixture(bin2hex(random_bytes(4)));
        $this->actingAs($user);
        $process = null; $pipes = [];
        try {
            DB::beginTransaction();
            SalesInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $php = getenv('TEST_PHP_BINARY') ?: PHP_BINARY;
            $process = proc_open([$php, base_path('tests/Support/SentInvoiceDeletionConcurrencyWorker.php'), (string) $invoice->id, (string) $user->id],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            if (! is_resource($process)) throw new \RuntimeException('Could not start the deletion worker.');
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 15);
            $this->assertSame("READY\n", fgets($pipes[1]));
            usleep(250000);
            $this->assertTrue(proc_get_status($process)['running'], 'The second deletion must wait for the invoice lock.');
            (new SalesInvoiceController)->destroy($invoice);
            DB::commit();
            $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            $exit = proc_close($process); $process = null;
            $this->assertSame(0, $exit, $error);
            $this->assertStringContainsString('ALREADY_DELETED', $output);
            $this->assertSame(1, DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->count());
            $this->assertEqualsWithDelta(0, (float) $account->fresh()->current_balance, 0.0001);
        } finally {
            while (DB::transactionLevel() > 0) DB::rollBack();
            if (is_resource($process)) {
                proc_terminate($process);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($process);
            }
            $reversalIds = DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->pluck('reversal_entry_id');
            DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->delete();
            DB::table('cashflow_entries')->whereIn('id', $reversalIds)->delete();
            DB::table('cashflow_entries')->where('id', $receipt->id)->delete();
            if ($invoice->fresh()) $invoice->delete();
            DB::table('audit_logs')->where('auditable_type', SalesInvoice::class)->where('auditable_id', $invoice->id)->delete();
            $account->delete(); $client->delete(); $user->delete();
        }
    }

    public function test_allocation_cannot_be_created_after_a_concurrent_invoice_deletion(): void
    {
        [$user, $client, $invoice, $account, $receipt] = $this->fixture(bin2hex(random_bytes(4)));
        $independent = CashflowEntry::create(['entry_date' => '2026-10-25', 'particular' => 'Independent receipt',
            'transaction_type' => 'credit', 'credit_amount' => 20, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $client->id]);
        $this->actingAs($user);
        $process = null; $pipes = [];
        try {
            DB::beginTransaction();
            (new SalesInvoiceController)->destroy($invoice);
            $php = getenv('TEST_PHP_BINARY') ?: PHP_BINARY;
            $process = proc_open([$php, base_path('tests/Support/SentInvoiceAllocationConcurrencyWorker.php'),
                (string) $invoice->id, (string) $independent->id], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            if (! is_resource($process)) throw new \RuntimeException('Could not start allocation worker.');
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 15);
            $this->assertSame("READY\n", fgets($pipes[1]));
            usleep(250000);
            $this->assertTrue(proc_get_status($process)['running'], 'Allocation must wait for the invoice deletion to commit.');
            DB::commit();
            $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            $exit = proc_close($process); $process = null;
            $this->assertSame(0, $exit, $error);
            $this->assertStringContainsString('MISSING', $output);
            $this->assertSame(0, DB::table('cashflow_allocations')->where('sales_invoice_id', $invoice->id)->count());
        } finally {
            while (DB::transactionLevel() > 0) DB::rollBack();
            if (is_resource($process)) {
                proc_terminate($process);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($process);
            }
            DB::table('cashflow_allocations')->whereIn('cashflow_entry_id', [$receipt->id, $independent->id])->delete();
            $reversalIds = DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->pluck('reversal_entry_id');
            DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->delete();
            DB::table('cashflow_entries')->whereIn('id', $reversalIds)->delete();
            DB::table('cashflow_entries')->whereIn('id', [$receipt->id, $independent->id])->delete();
            if ($invoice->fresh()) $invoice->delete();
            DB::table('audit_logs')->where('auditable_type', SalesInvoice::class)->where('auditable_id', $invoice->id)->delete();
            $account->delete(); $client->delete(); $user->delete();
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('receiptRaceModes')]
    public function test_quick_and_invoice_receipts_serialize_with_invoice_changes(string $mode): void
    {
        [$user, $client, $invoice, $account, $receipt] = $this->fixture(bin2hex(random_bytes(4)));
        $this->actingAs($user);
        $process = null; $pipes = [];
        try {
            DB::beginTransaction();
            if ($mode === 'quick') {
                (new SalesInvoiceController)->destroy($invoice);
            } else {
                SalesInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail()->update(['currency' => 'USD']);
            }
            $php = getenv('TEST_PHP_BINARY') ?: PHP_BINARY;
            $process = proc_open([$php, base_path('tests/Support/SentInvoiceQuickReceiptConcurrencyWorker.php'), $mode,
                (string) $invoice->id, (string) $user->id, (string) $account->id, (string) $client->id],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            if (! is_resource($process)) throw new \RuntimeException('Could not start receipt worker.');
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 15);
            $this->assertSame("READY\n", fgets($pipes[1]));
            usleep(250000);
            $this->assertTrue(proc_get_status($process)['running'], 'The receipt must wait on the invoice change.');
            DB::commit();
            $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            $exit = proc_close($process); $process = null;
            $this->assertSame(0, $exit, $error);
            $this->assertStringContainsString('REJECTED', $output);
            $this->assertSame(0, CashflowEntry::where('particular', 'Concurrent fictional receipt')->where('account_id', $account->id)->count());
        } finally {
            while (DB::transactionLevel() > 0) DB::rollBack();
            if (is_resource($process)) {
                proc_terminate($process);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($process);
            }
            $reversalIds = DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->pluck('reversal_entry_id');
            DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->delete();
            DB::table('cashflow_entries')->whereIn('id', $reversalIds)->delete();
            DB::table('cashflow_entries')->where('account_id', $account->id)->delete();
            if ($invoice->fresh()) $invoice->delete();
            DB::table('audit_logs')->where('auditable_type', SalesInvoice::class)->where('auditable_id', $invoice->id)->delete();
            $account->delete(); $client->delete(); $user->delete();
        }
    }

    public static function receiptRaceModes(): array
    {
        return ['quick receipt after deletion' => ['quick'], 'invoice receipt after currency edit' => ['invoice']];
    }

    public function test_shipment_cost_mirror_is_detached_not_reversed_on_mysql(): void
    {
        DB::beginTransaction();
        try {
            [$user, $client, $invoice, $account, $receipt] = $this->fixture(bin2hex(random_bytes(4)));
            $this->actingAs($user);
            $shipment = \App\Models\Shipment::create(['shipment_number' => 'COST-'.bin2hex(random_bytes(4)),
                'identity_name' => 'Fictional shipment', 'sales_invoice_id' => $invoice->id]);
            $expense = CashflowEntry::create(['entry_date' => '2026-10-25', 'particular' => 'Fictional freight',
                'transaction_type' => 'debit', 'debit_amount' => 12.125, 'currency' => 'INR',
                'account_id' => $account->id, 'sales_invoice_id' => $invoice->id]);
            $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
                'amount' => 12.13, 'amount_in_inr' => 12.13, 'paid_account_id' => $account->id, 'cashflow_entry_id' => $expense->id]);
            CashflowLedger::recalculateAccount($account->id);
            $this->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
            $this->assertNull($expense->fresh()->sales_invoice_id);
            $this->assertSame($expense->id, (int) $cost->fresh()->cashflow_entry_id);
            $this->assertSame(1, DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->count());
            $this->assertEqualsWithDelta(-12.125, (float) $account->fresh()->current_balance, 0.0001);
        } finally {
            while (DB::transactionLevel() > 0) DB::rollBack();
        }
    }

    public function test_packing_source_guard_waits_for_invoice_deletion_and_rejects_stale_lines(): void
    {
        [$user, $client, $invoice, $account, $receipt] = $this->fixture(bin2hex(random_bytes(4)));
        $lineId = $invoice->items()->firstOrFail()->id;
        $this->actingAs($user);
        $process = null; $pipes = [];
        try {
            DB::beginTransaction();
            (new SalesInvoiceController)->destroy($invoice);
            $php = getenv('TEST_PHP_BINARY') ?: PHP_BINARY;
            $process = proc_open([$php, base_path('tests/Support/SentInvoicePackingConcurrencyWorker.php'),
                (string) $invoice->id, (string) $lineId], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            if (! is_resource($process)) throw new \RuntimeException('Could not start packing source worker.');
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 15);
            $this->assertSame("READY\n", fgets($pipes[1]));
            usleep(250000);
            $this->assertTrue(proc_get_status($process)['running'], 'The source guard must wait for invoice deletion.');
            DB::commit();
            $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            $exit = proc_close($process); $process = null;
            $this->assertSame(0, $exit, $error);
            $this->assertStringContainsString('MISSING', $output);
        } finally {
            while (DB::transactionLevel() > 0) DB::rollBack();
            if (is_resource($process)) {
                proc_terminate($process);
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                proc_close($process);
            }
            $reversalIds = DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->pluck('reversal_entry_id');
            DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->delete();
            DB::table('cashflow_entries')->whereIn('id', $reversalIds)->delete();
            DB::table('cashflow_entries')->where('id', $receipt->id)->delete();
            if ($invoice->fresh()) $invoice->delete();
            DB::table('audit_logs')->where('auditable_type', SalesInvoice::class)->where('auditable_id', $invoice->id)->delete();
            $account->delete(); $client->delete(); $user->delete();
        }
    }

}

<?php

namespace Tests\Integration;

use App\Models\AuditLog;
use App\Models\CashflowAccount;
use App\Models\CashflowEntry;
use App\Models\Client;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceEInvoice;
use App\Models\SalesInvoiceNote;
use App\Models\User;
use App\Services\CashflowLedger;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\IsolatedDatabase;
use Tests\TestCase;

/** IT-SALES-039/040: sending alone must not make a sales invoice immutable. */
class SentSalesInvoiceMutationTest extends TestCase
{
    use IsolatedDatabase;

    private User $operator;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedDatabase();
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]), Artisan::output());
        Storage::fake('public');
        $this->operator = User::create(['name' => 'Fictional accounts', 'email' => 'sent-invoice@example.test',
            'password' => 'fixture', 'role' => 'admin', 'access_profile' => 'full']);
        $this->client = Client::create(['client_number' => 'SENT-FIXTURE', 'company_name' => 'Fictional customer']);
        $this->actingAs($this->operator);
    }

    private function invoice(array $changes = []): SalesInvoice
    {
        $invoice = SalesInvoice::create(array_merge(['invoice_number' => 'SENT-INV-01', 'invoice_type' => 'tax',
            'status' => 'sent', 'sent_at' => now(), 'client_id' => $this->client->id,
            'client_company_name' => $this->client->company_name, 'invoice_date' => now()->toDateString(),
            'currency' => 'INR', 'gst_type' => 'export', 'total_amount' => 100, 'subtotal' => 100,
            'taxable_amount' => 100, 'balance_amount' => 100], $changes));
        $invoice->items()->create(['product_name' => 'Carton', 'quantity' => 1, 'unit' => 'pcs',
            'unit_price' => 100, 'gross_amount' => 100, 'taxable_amount' => 100, 'line_total' => 100]);
        return $invoice;
    }

    private function payload(SalesInvoice $invoice, array $changes = []): array
    {
        return array_replace(['invoice_number' => $invoice->invoice_number, 'invoice_type' => $invoice->invoice_type,
            'status' => $invoice->status, 'client_id' => $invoice->client_id,
            'invoice_date' => $invoice->invoice_date->toDateString(), 'currency' => $invoice->currency,
            'gst_type' => 'export', 'amount_paid' => (float) $invoice->amount_paid,
            'items' => [['product_name' => 'Carton', 'quantity' => 2, 'unit' => 'pcs', 'unit_price' => 100, 'gst_percent' => 0]]], $changes);
    }

    public function test_a_sent_tax_invoice_can_change_its_lines_and_totals(): void
    {
        $invoice = $this->invoice();
        $response = $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $this->payload($invoice));
        $this->assertSame(route('sales-invoices.show', $invoice), $response->headers->get('Location'), json_encode(session('errors')) ?: '');
        $response->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame('sent', $invoice->status);
        $this->assertSame(2.0, (float) $invoice->items()->first()->quantity);
        $this->assertSame(200.0, (float) $invoice->total_amount);
        $this->assertSame(200.0, (float) $invoice->balance_amount);
    }

    public function test_a_sent_tax_invoice_without_financial_links_can_be_permanently_deleted_with_audit(): void
    {
        $invoice = $this->invoice();
        $response = $this->from(route('sales-invoices.show', $invoice))->delete(route('sales-invoices.destroy', $invoice));
        $this->assertSame(route('sales-invoices.index'), $response->headers->get('Location'));
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sales_invoices', ['id' => $invoice->id]);
        $event = AuditLog::where('auditable_type', SalesInvoice::class)->where('auditable_id', $invoice->id)
            ->where('event', 'sales-invoices.deleted')->firstOrFail();
        $this->assertSame($invoice->invoice_number, data_get($event->context, 'invoice.invoice_number'));
    }

    public function test_active_irn_prevents_financial_changes_and_deletion_until_cancelled(): void
    {
        $invoice = $this->invoice();
        $registration = SalesInvoiceEInvoice::create(['sales_invoice_id' => $invoice->id, 'status' => 'registered',
            'irn' => str_repeat('A', 64), 'ack_date' => now(), 'provider' => 'manual']);
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $this->payload($invoice))
            ->assertSessionHasErrors('invoice');
        $this->from(route('sales-invoices.show', $invoice))->delete(route('sales-invoices.destroy', $invoice))
            ->assertSessionHasErrors('invoice');
        $this->assertDatabaseHas('sales_invoices', ['id' => $invoice->id, 'total_amount' => 100]);
        $registration->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => '2']);
        $this->from(route('sales-invoices.show', $invoice))->delete(route('sales-invoices.destroy', $invoice))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sales_invoices', ['id' => $invoice->id]);
        $snapshot = AuditLog::where('event', 'sales-invoices.deleted')->where('auditable_id', $invoice->id)->firstOrFail()->context;
        $this->assertSame('cancelled', data_get($snapshot, 'e_invoice.status'));
        $this->assertSame(str_repeat('A', 64), data_get($snapshot, 'e_invoice.irn'));
    }

    public function test_deletion_posts_an_offset_without_changing_the_original_receipt(): void
    {
        $invoice = $this->invoice();
        $account = CashflowAccount::create(['account_name' => 'Fictional bank', 'currency' => 'INR', 'opening_balance' => 0]);
        $receipt = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Fictional receipt',
            'transaction_type' => 'credit', 'credit_amount' => 60, 'debit_amount' => 0, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id]);
        CashflowLedger::recalculateAccount($account->id);
        $this->assertSame(60.0, (float) $account->fresh()->current_balance);
        $this->from(route('sales-invoices.show', $invoice))->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sales_invoices', ['id' => $invoice->id]);
        $this->assertNull($receipt->fresh()->sales_invoice_id);
        $this->assertSame(60.0, (float) $receipt->fresh()->credit_amount);
        $this->assertSame(0.0, (float) $account->fresh()->current_balance);
        $reversal = CashflowEntry::where('account_id', $account->id)->where('id', '!=', $receipt->id)->firstOrFail();
        $this->assertSame(60.0, (float) $reversal->debit_amount);
        $this->assertStringContainsString('not a bank refund', strtolower($reversal->notes));
    }

    public function test_deletion_reverses_only_the_selected_slice_and_retains_note_history(): void
    {
        $invoice = $this->invoice();
        $other = $this->invoice(['invoice_number' => 'SENT-INV-02']);
        $account = CashflowAccount::create(['account_name' => 'Fictional bank', 'currency' => 'INR', 'opening_balance' => 0]);
        $receipt = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Shared receipt',
            'transaction_type' => 'credit', 'credit_amount' => 100, 'debit_amount' => 0, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id]);
        $selected = $receipt->allocations()->create(['sales_invoice_id' => $invoice->id, 'amount' => 40,
            'document_amount' => 40, 'currency' => 'INR', 'document_currency' => 'INR']);
        $untouched = $receipt->allocations()->create(['sales_invoice_id' => $other->id, 'amount' => 60,
            'document_amount' => 60, 'currency' => 'INR', 'document_currency' => 'INR']);
        $note = SalesInvoiceNote::create(['sales_invoice_id' => $invoice->id, 'number' => 'TEST-CN-1',
            'kind' => 'credit', 'note_date' => now()->toDateString(), 'reason' => 'Fixture',
            'subtotal' => 10, 'total' => 10, 'status' => 'issued']);
        CashflowLedger::recalculateAccount($account->id);
        $this->from(route('sales-invoices.show', $invoice))->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('cashflow_allocations', ['id' => $selected->id]);
        $this->assertDatabaseHas('cashflow_allocations', ['id' => $untouched->id, 'sales_invoice_id' => $other->id, 'amount' => 60]);
        $this->assertSame(60.0, (float) $account->fresh()->current_balance);
        $this->assertSame(0.0, $receipt->fresh()->unallocatedAmount(), 'The reversed slice cannot be allocated again.');
        $snapshot = AuditLog::where('event', 'sales-invoices.deleted')->where('auditable_id', $invoice->id)->firstOrFail()->context;
        $this->assertSame($note->number, data_get($snapshot, 'notes.0.number'));
        $this->assertDatabaseMissing('sales_invoice_notes', ['id' => $note->id]);
    }

    public function test_currency_and_client_change_reassigns_a_receipt_only_with_an_explicit_rate(): void
    {
        $invoice = $this->invoice(['amount_paid' => 10]);
        $newClient = Client::create(['client_number' => 'NEXT', 'company_name' => 'Next customer']);
        $account = CashflowAccount::create(['account_name' => 'FX bank', 'currency' => 'INR', 'opening_balance' => 0]);
        $receipt = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Receipt',
            'transaction_type' => 'credit', 'credit_amount' => 60, 'debit_amount' => 0, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id]);
        CashflowLedger::recalculateAccount($account->id);
        $payload = $this->payload($invoice, ['currency' => 'USD', 'client_id' => $newClient->id]);
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $payload)
            ->assertSessionHasErrors('payment_reassignment_rate');
        $this->assertSame('INR', $invoice->fresh()->currency);
        $this->assertSame($invoice->id, $receipt->fresh()->sales_invoice_id);

        // One old invoice currency unit = 0.01 new invoice currency units.
        $payload['payment_reassignment_rate'] = 0.01;
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $payload)
            ->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame($newClient->id, $invoice->client_id);
        $this->assertSame('USD', $invoice->currency);
        $this->assertSame(0.7, $invoice->receivedAmount());
        $this->assertSame(0.1, (float) $invoice->amount_paid);
        $this->assertSame(60.0, (float) $account->fresh()->current_balance);
        $this->assertSame(60.0, (float) $receipt->fresh()->credit_amount);
        $allocation = $invoice->cashflowAllocations()->firstOrFail();
        $this->assertSame(60.0, (float) $allocation->amount);
        $this->assertSame(0.6, (float) $allocation->document_amount);
        $this->assertSame('USD', $allocation->document_currency);
    }

    public function test_edit_keeps_return_line_identity_and_applies_credit_to_stored_balance(): void
    {
        $invoice = $this->invoice();
        $item = $invoice->items()->firstOrFail();
        $note = SalesInvoiceNote::create(['sales_invoice_id' => $invoice->id, 'number' => 'RETURN-1',
            'kind' => 'credit', 'is_return' => true, 'note_date' => now()->toDateString(), 'reason' => 'Fixture',
            'lines' => [['item_id' => $item->id, 'product_name' => 'Carton', 'quantity' => 0.5, 'amount' => 25]],
            'subtotal' => 25, 'total' => 25, 'status' => 'issued']);
        $payload = $this->payload($invoice, ['items' => [['id' => $item->id, 'product_name' => 'Carton',
            'quantity' => 2, 'unit' => 'pcs', 'unit_price' => 100, 'gst_percent' => 0]]]);
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame($item->id, $invoice->fresh()->items()->firstOrFail()->id);
        $this->assertSame($item->id, $note->fresh()->lines[0]['item_id']);
        $this->assertSame(175.0, (float) $invoice->fresh()->balance_amount);
        $this->assertSame(175.0, $invoice->fresh()->balanceDue());
    }

    public function test_deleting_a_full_tax_conversion_restores_pi_and_receipts_instead_of_offsetting(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'PI-FULL', 'amount_paid' => 20]);
        $account = CashflowAccount::create(['account_name' => 'Conversion bank', 'currency' => 'INR', 'opening_balance' => 0]);
        $receipt = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'PI receipt',
            'transaction_type' => 'credit', 'credit_amount' => 30, 'debit_amount' => 0, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id, 'sales_invoice_id' => $pi->id]);
        CashflowLedger::recalculateAccount($account->id);
        $this->post(route('sales-invoices.convert', $pi))->assertSessionHasNoErrors();
        $tax = $pi->fresh()->convertedInvoice;
        $this->assertNotNull($tax);
        $this->from(route('sales-invoices.show', $tax))->delete(route('sales-invoices.destroy', $tax))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sales_invoices', ['id' => $tax->id]);
        $this->assertNull($pi->fresh()->converted_invoice_id);
        $this->assertSame(50.0, $pi->fresh()->receivedAmount());
        $this->assertSame($pi->id, $receipt->fresh()->sales_invoice_id);
        $this->assertSame(30.0, (float) $account->fresh()->current_balance);
        $this->assertSame(1, CashflowEntry::count());
    }

    public function test_deleting_cash_sibling_reopens_only_its_share_even_when_a_tax_remainder_exists(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'PI-SIBLINGS', 'amount_paid' => 30]);
        $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
            'transfer_received' => 10])->assertSessionHasNoErrors();
        $cash = SalesInvoice::where('source_proforma_id', $pi->id)->where('invoice_type', 'cash')->firstOrFail();
        $this->post(route('sales-invoices.convert', $pi))->assertSessionHasNoErrors();
        $tax = $pi->fresh()->convertedInvoice;
        $this->assertNotNull($tax);
        $this->assertSame(60.0, (float) $tax->total_amount);
        $this->from(route('sales-invoices.show', $cash))->delete(route('sales-invoices.destroy', $cash))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sales_invoices', ['id' => $cash->id]);
        $this->assertDatabaseHas('sales_invoices', ['id' => $tax->id]);
        $this->assertSame(40.0, $pi->fresh()->receivableTotal());
        $this->assertFalse($pi->fresh()->isSuperseded());
        $this->assertSame(10.0, $pi->fresh()->receivedAmount());
        $this->assertSame(20.0, $tax->fresh()->receivedAmount());
        $this->assertSame(100.0, $pi->fresh()->receivableTotal() + $tax->fresh()->receivableTotal());
    }

    public function test_deleting_source_pi_detaches_children_without_deleting_or_reversing_them(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'PI-DELETE']);
        $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
            'transfer_received' => 0])->assertSessionHasNoErrors();
        $cash = SalesInvoice::where('source_proforma_id', $pi->id)->firstOrFail();
        $this->from(route('sales-invoices.show', $pi))->delete(route('sales-invoices.destroy', $pi))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sales_invoices', ['id' => $pi->id]);
        $this->assertDatabaseHas('sales_invoices', ['id' => $cash->id, 'source_proforma_id' => null]);
        $this->assertFalse($cash->fresh()->isConvertedCash());
        $this->assertSame(40.0, (float) $cash->fresh()->total_amount);
    }

    public function test_sent_then_draft_deletion_retains_sends_and_attachment_files(): void
    {
        $invoice = $this->invoice();
        Storage::disk('public')->put('invoices/evidence.txt', 'original attachment');
        $invoice->attachments()->create(['file_path' => 'invoices/evidence.txt', 'title' => 'Evidence']);
        $invoice->sends()->create(['channel' => 'email', 'recipients' => 'client@example.test', 'subject' => 'Invoice', 'message' => 'Fixture', 'sent_at' => now()]);
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $this->payload($invoice, ['status' => 'draft']))
            ->assertSessionHasNoErrors();
        $this->from(route('sales-invoices.show', $invoice))->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $event = AuditLog::where('event', 'sales-invoices.deleted')->where('auditable_id', $invoice->id)->first();
        $this->assertNotNull($event, 'Deletion must be audited even if an invoice was set back to draft.');
        $snapshot = $event->context;
        $this->assertCount(1, $snapshot['sends']);
        $this->assertSame('invoices/evidence.txt', data_get($snapshot, 'attachments.0.file_path'));
        Storage::disk('public')->assertExists('invoices/evidence.txt');
    }


    public function test_a_converted_cash_invoice_can_be_edited_without_rewriting_the_source_share(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'PI-EDIT-CHILD']);
        $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
            'transfer_received' => 0])->assertSessionHasNoErrors();
        $cash = SalesInvoice::where('source_proforma_id', $pi->id)->firstOrFail();
        $this->get(route('sales-invoices.edit', $cash))->assertOk();
        $payload = $this->payload($cash, ['gst_type' => 'none', 'items' => [['id' => $cash->items()->first()->id,
            'product_name' => 'Updated value', 'quantity' => 1, 'unit' => 'lot', 'unit_price' => 50, 'gst_percent' => 0]]]);
        $this->from(route('sales-invoices.edit', $cash))->put(route('sales-invoices.update', $cash), $payload)->assertSessionHasNoErrors();
        $this->assertSame(50.0, (float) $cash->fresh()->total_amount);
        $this->assertSame(60.0, $pi->fresh()->receivableTotal());
        $this->assertSame(40.0, (float) $cash->fresh()->conversion_total_amount);
        $this->delete(route('sales-invoices.destroy', $cash))->assertSessionHasNoErrors();
        $this->assertSame(100.0, $pi->fresh()->receivableTotal());
    }

    public function test_editing_a_source_pi_reopens_only_the_increase_and_keeps_child_claims(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'PI-EDIT-SOURCE']);
        $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
            'transfer_received' => 0])->assertSessionHasNoErrors();
        $this->post(route('sales-invoices.convert', $pi))->assertSessionHasNoErrors();
        $tax = $pi->fresh()->convertedInvoice;
        $item = $pi->items()->first();
        $payload = $this->payload($pi, ['items' => [['id' => $item->id, 'product_name' => 'Carton',
            'quantity' => 2, 'unit' => 'pcs', 'unit_price' => 100, 'gst_percent' => 0]]]);
        $this->from(route('sales-invoices.edit', $pi))->put(route('sales-invoices.update', $pi), $payload)->assertSessionHasNoErrors();
        $this->assertSame(100.0, $pi->fresh()->receivableTotal());
        $this->assertFalse($pi->fresh()->isSuperseded());
        $this->assertSame(60.0, (float) $tax->fresh()->total_amount);
        $cash = SalesInvoice::where('source_proforma_id', $pi->id)->where('invoice_type', 'cash')->firstOrFail();
        $this->assertSame(40.0, (float) $cash->total_amount);
        $this->assertSame(200.0, $pi->fresh()->receivableTotal() + (float) $tax->fresh()->total_amount + (float) $cash->total_amount);
    }

    public function test_currency_edit_of_converted_cash_can_be_reversed_back_to_source_units(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'PI-CHILD-FX', 'amount_paid' => 10]);
        $account = CashflowAccount::create(['account_name' => 'Child FX bank', 'currency' => 'INR', 'opening_balance' => 0]);
        $receipt = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Receipt',
            'transaction_type' => 'credit', 'credit_amount' => 30, 'debit_amount' => 0, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id, 'sales_invoice_id' => $pi->id]);
        CashflowLedger::recalculateAccount($account->id);
        $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
            'transfer_received' => 40])->assertSessionHasNoErrors();
        $cash = SalesInvoice::where('source_proforma_id', $pi->id)->firstOrFail();
        $payload = $this->payload($cash, ['currency' => 'USD', 'gst_type' => 'none', 'payment_reassignment_rate' => 0.01,
            'items' => [['id' => $cash->items()->first()->id, 'product_name' => 'Updated', 'quantity' => 1,
                'unit' => 'lot', 'unit_price' => 0.4, 'gst_percent' => 0]]]);
        $this->from(route('sales-invoices.edit', $cash))->put(route('sales-invoices.update', $cash), $payload)->assertSessionHasNoErrors();
        $this->assertSame(0.4, $cash->fresh()->receivedAmount());
        $this->from(route('sales-invoices.show', $cash))->delete(route('sales-invoices.destroy', $cash))->assertSessionHasNoErrors();
        $this->assertSame(40.0, $pi->fresh()->receivedAmount());
        $this->assertSame(100.0, $pi->fresh()->receivableTotal());
        $this->assertSame(30.0, (float) $account->fresh()->current_balance);
        $this->assertSame(30.0, (float) $receipt->fresh()->credit_amount);
    }

    public function test_currency_edit_of_a_source_preserves_children_in_their_own_currencies(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'PI-SOURCE-FX', 'amount_paid' => 10]);
        $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
            'transfer_received' => 10])->assertSessionHasNoErrors();
        $cash = SalesInvoice::where('source_proforma_id', $pi->id)->firstOrFail();
        $this->post(route('sales-invoices.convert', $pi))->assertSessionHasNoErrors();
        $tax = $pi->fresh()->convertedInvoice;
        $payload = $this->payload($pi->fresh(), ['currency' => 'USD', 'payment_reassignment_rate' => 0.01,
            'items' => [['id' => $pi->items()->first()->id, 'product_name' => 'Carton', 'quantity' => 1,
                'unit' => 'pcs', 'unit_price' => 1, 'gst_percent' => 0]]]);
        $this->from(route('sales-invoices.edit', $pi))->put(route('sales-invoices.update', $pi), $payload)->assertSessionHasNoErrors();
        $this->assertSame('INR', $cash->fresh()->currency);
        $this->assertSame(40.0, (float) $cash->fresh()->total_amount);
        $this->assertSame(60.0, (float) $tax->fresh()->total_amount);
        $this->from(route('sales-invoices.show', $cash))->delete(route('sales-invoices.destroy', $cash))->assertSessionHasNoErrors();
        $this->assertSame(0.4, $pi->fresh()->receivableTotal());
        $this->assertSame(0.1, $pi->fresh()->receivedAmount());
        $this->assertSame(0.3, $pi->fresh()->balanceDue());
    }


    public function test_registered_irn_protects_seller_identity_and_cancellation_status(): void
    {
        $invoice = $this->invoice(['seller_company_name' => 'Original seller']);
        SalesInvoiceEInvoice::create(['sales_invoice_id' => $invoice->id, 'status' => 'registered',
            'irn' => str_repeat('C', 64), 'ack_date' => now(), 'provider' => 'manual']);
        $sameItems = [['id' => $invoice->items()->first()->id, 'product_name' => 'Carton', 'quantity' => 1,
            'unit' => 'pcs', 'unit_price' => 100, 'gst_percent' => 18, 'discount_percent' => 0]];
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice),
            $this->payload($invoice, ['items' => $sameItems, 'seller_company_name' => 'Different seller']))->assertSessionHasErrors('invoice');
        $this->assertSame('Original seller', $invoice->fresh()->seller_company_name);
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice),
            $this->payload($invoice, ['items' => $sameItems, 'status' => 'cancelled']))->assertSessionHasErrors('invoice');
        $this->assertSame('sent', $invoice->fresh()->status);
    }

    public function test_editing_the_invoice_invalidates_a_pending_gst_payload_instead_of_registering_stale_data(): void
    {
        $invoice = $this->invoice();
        $registration = SalesInvoiceEInvoice::create(['sales_invoice_id' => $invoice->id, 'status' => 'pending',
            'request_payload' => ['DocDtls' => ['No' => $invoice->invoice_number]], 'provider' => 'manual']);
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $this->payload($invoice))
            ->assertSessionHasNoErrors();
        $this->assertSame('failed', $registration->fresh()->status);
        $this->post(route('sales-invoices.einvoice.record', $invoice), ['irn' => str_repeat('D', 64)])
            ->assertSessionHas('error');
        $this->assertNull($registration->fresh()->irn);
    }


    public function test_currency_and_identity_edit_preserves_note_document_and_converts_only_its_application(): void
    {
        $invoice = $this->invoice();
        $note = SalesInvoiceNote::create(['sales_invoice_id' => $invoice->id, 'number' => 'FX-CREDIT-1',
            'kind' => 'credit', 'note_date' => now()->toDateString(), 'reason' => 'Fixture',
            'subtotal' => 10, 'total' => 10, 'status' => 'issued']);
        $newClient = Client::create(['client_number' => 'NOTE-NEW', 'company_name' => 'New account']);
        $payload = $this->payload($invoice, ['currency' => 'USD', 'client_id' => $newClient->id, 'invoice_number' => 'EDITED-INV']);
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $payload)
            ->assertSessionHasErrors('payment_reassignment_rate');
        $payload['payment_reassignment_rate'] = 0.01;
        $this->from(route('sales-invoices.edit', $invoice))->put(route('sales-invoices.update', $invoice), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(10.0, (float) $note->fresh()->total, 'The issued note itself is not rewritten.');
        $this->assertSame(0.1, $invoice->fresh()->creditedTotal(), 'Only the application is translated to the new invoice currency.');
        $this->assertSame(199.9, $invoice->fresh()->balanceDue());
        $this->assertSame(199.9, (float) $invoice->fresh()->balance_amount);
        $this->get(route('sales-invoice-notes.print', $note))->assertOk()->assertSee('SENT-INV-01')->assertSee('Fictional customer');
        $summary = app(\App\Services\ClientAccountSummary::class)->forClient($newClient);
        $this->assertSame(199.9, collect($summary['currencies'])->firstWhere('currency', 'USD')['balance_due']);
    }


    public function test_registered_irn_treats_numeric_document_numbers_and_hsn_as_text(): void
    {
        $invoice = $this->invoice(['invoice_number' => '00123']);
        $item = $invoice->items()->first();
        $item->update(['hsn_sac' => '001234']);
        $service = app(\App\Services\SalesInvoiceAdjustment::class);
        $items = [['id' => $item->id, 'product_name' => 'Carton', 'quantity' => 1, 'unit' => 'pcs',
            'unit_price' => 100, 'gst_percent' => 18, 'discount_percent' => 0, 'hsn_sac' => '1234']];
        $changes = $service->financialChanges($invoice->fresh(), ['invoice_number' => '123'], $items);
        $this->assertContains('invoice number', $changes);
        $this->assertContains('line items', $changes);
    }


    public function test_shared_receipt_reassignment_follows_the_invoice_in_both_client_statements(): void
    {
        $invoice = $this->invoice();
        $other = $this->invoice(['invoice_number' => 'OTHER-SHARED']);
        $new = Client::create(['client_number' => 'SHARED-NEW', 'company_name' => 'New customer']);
        $account = CashflowAccount::create(['account_name' => 'Shared bank', 'currency' => 'INR', 'opening_balance' => 0]);
        $entry = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Shared receipt',
            'transaction_type' => 'credit', 'credit_amount' => 100, 'debit_amount' => 0, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id]);
        $entry->allocations()->create(['sales_invoice_id' => $invoice->id, 'amount' => 40, 'document_amount' => 40,
            'currency' => 'INR', 'document_currency' => 'INR']);
        $otherAllocation = $entry->allocations()->create(['sales_invoice_id' => $other->id, 'amount' => 60, 'document_amount' => 60,
            'currency' => 'INR', 'document_currency' => 'INR']);
        $this->put(route('sales-invoices.update', $invoice), $this->payload($invoice, ['client_id' => $new->id]))->assertSessionHasNoErrors();
        $this->assertSame(60.0, $other->fresh()->receivedAmount());
        $this->assertSame(40.0, $invoice->fresh()->receivedAmount());
        $this->assertSame(60.0, (float) $otherAllocation->fresh()->amount);
        $statements = app(\App\Services\PartyStatement::class);
        $this->assertSame(40.0, $statements->build('client', $this->client->id, null, null)['totals']['closing']);
        $this->assertSame(160.0, $statements->build('client', $new->id, null, null)['totals']['closing']);
    }

    public function test_statement_includes_live_credit_note_in_the_invoice_currency(): void
    {
        $invoice = $this->invoice();
        SalesInvoiceNote::create(['sales_invoice_id' => $invoice->id, 'number' => 'STATEMENT-NOTE',
            'kind' => 'credit', 'note_date' => now()->toDateString(), 'reason' => 'Fixture',
            'subtotal' => 10, 'total' => 10, 'status' => 'issued']);
        $statement = app(\App\Services\PartyStatement::class)->build('client', $this->client->id, null, null);
        $this->assertSame(90.0, $statement['totals']['closing']);
    }


    public function test_published_invoice_statement_counts_only_its_reassigned_fx_receipt(): void
    {
        $invoice = $this->invoice(['show_client_portal' => true]);
        $new = Client::create(['client_number' => 'PORTAL-NEW', 'company_name' => 'Portal customer']);
        $account = CashflowAccount::create(['account_name' => 'Portal bank', 'currency' => 'INR', 'opening_balance' => 0]);
        $receipt = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Receipt',
            'transaction_type' => 'credit', 'credit_amount' => 60, 'debit_amount' => 0, 'currency' => 'INR',
            'accounting_status' => 'booked', 'account_id' => $account->id, 'client_id' => $this->client->id,
            'sales_invoice_id' => $invoice->id]);
        $this->put(route('sales-invoices.update', $invoice), $this->payload($invoice, ['currency' => 'USD',
            'client_id' => $new->id, 'payment_reassignment_rate' => 0.01, 'show_client_portal' => 1]))->assertSessionHasNoErrors();
        $statement = app(\App\Services\PartyStatement::class)->build('client', $new->id, null, null,
            ['currency' => 'USD', 'client_portal' => true]);
        $this->assertSame(199.4, $statement['totals']['closing']);
        $this->assertSame(60.0, (float) $receipt->fresh()->credit_amount);
    }


    public function test_deletion_audits_a_packing_list_linked_only_by_its_source_pointer(): void
    {
        $invoice = $this->invoice();
        $id = \Illuminate\Support\Facades\DB::table('packaging_lists')->insertGetId([
            'packing_number' => 'SOURCE-ONLY', 'packing_date' => now()->toDateString(),
            'from_name' => 'Seller', 'bill_to_name' => 'Buyer', 'ship_to_name' => 'Buyer',
            'source_type' => 'sales_invoice', 'source_id' => $invoice->id, 'sales_invoice_id' => null,
        ]);
        $this->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('packaging_lists', ['id' => $id, 'source_type' => null, 'source_id' => null]);
        $context = AuditLog::where('event', 'sales-invoices.deleted')->where('auditable_id', $invoice->id)->firstOrFail()->context;
        $this->assertSame($id, data_get($context, 'dependent_links.packaging_lists.0.id'));
        $this->assertSame($invoice->id, data_get($context, 'dependent_links.packaging_lists.0.source_id'));
    }


    public function test_portal_invoice_balance_and_statement_apply_issued_notes(): void
    {
        $invoice = $this->invoice(['show_client_portal' => true]);
        SalesInvoiceNote::create(['sales_invoice_id' => $invoice->id, 'number' => 'PORTAL-CREDIT',
            'kind' => 'credit', 'note_date' => now()->toDateString(), 'reason' => 'Fixture',
            'subtotal' => 10, 'total' => 10, 'status' => 'issued']);
        $statement = app(\App\Services\PartyStatement::class)->build('client', $this->client->id, null, null,
            ['currency' => 'INR', 'client_portal' => true]);
        $this->assertSame(90.0, $statement['totals']['closing']);
        $this->assertSame(90.0, $invoice->fresh()->clientPortalBalanceDue());
    }

    public function test_statement_list_includes_the_invoice_opening_payment(): void
    {
        $this->invoice(['amount_paid' => 20]);
        $statements = app(\App\Services\PartyStatement::class);
        $this->assertSame(80.0, $statements->build('client', $this->client->id, null, null)['totals']['closing']);
        $activity = $statements->activity('client', null, null);
        $this->assertSame(80.0, collect($activity['rows'])->firstWhere('party_id', $this->client->id)['closing']);
    }

    public function test_statement_names_invoice_deletion_offsets_as_erp_entries_not_bank_refunds(): void
    {
        $invoice = $this->invoice();
        $account = CashflowAccount::create(['account_name' => 'Statement bank', 'currency' => 'INR', 'opening_balance' => 0]);
        CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Receipt',
            'transaction_type' => 'credit', 'credit_amount' => 30, 'debit_amount' => 0, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id]);
        $this->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $statement = app(\App\Services\PartyStatement::class)->build('client', $this->client->id, null, null);
        $this->assertSame(0.0, $statement['totals']['closing']);
        $offset = collect($statement['rows'])->first(fn ($row) => (float) $row['debit'] === 30.0);
        $this->assertStringContainsString('ERP', $offset['particular']);
        $this->assertStringNotContainsString('Refund', $offset['particular']);
    }


    public function test_portal_fx_invoice_allocation_and_project_only_slice_are_not_conflated(): void
    {
        $project = \App\Models\Project::forceCreate(['project_number' => 'PORTAL-FX-PROJECT', 'name' => 'Portal project',
            'client_id' => $this->client->id, 'show_client_portal' => true]);
        $invoice = $this->invoice(['show_client_portal' => true, 'project_id' => $project->id]);
        $account = CashflowAccount::create(['account_name' => 'Portal FX project bank', 'currency' => 'INR', 'opening_balance' => 0]);
        $entry = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Shared project receipt',
            'transaction_type' => 'credit', 'credit_amount' => 100, 'debit_amount' => 0, 'currency' => 'INR',
            'accounting_status' => 'booked', 'account_id' => $account->id, 'client_id' => $this->client->id]);
        $entry->allocations()->create(['sales_invoice_id' => $invoice->id, 'project_id' => $project->id,
            'amount' => 60, 'document_amount' => 60, 'currency' => 'INR', 'document_currency' => 'INR']);
        $entry->allocations()->create(['project_id' => $project->id, 'amount' => 20, 'currency' => 'INR']);
        $this->put(route('sales-invoices.update', $invoice), $this->payload($invoice,
            ['project_id' => $project->id, 'currency' => 'USD', 'payment_reassignment_rate' => 0.01, 'show_client_portal' => 1]))
            ->assertSessionHasNoErrors();
        $service = app(\App\Services\PartyStatement::class);
        $usd = $service->build('client', $this->client->id, null, null, ['currency' => 'USD', 'client_portal' => true]);
        $inr = $service->build('client', $this->client->id, null, null, ['currency' => 'INR', 'client_portal' => true]);
        $this->assertSame(199.4, $usd['totals']['closing']);
        $this->assertSame(-20.0, $inr['totals']['closing']);
        $this->assertSame(100.0, (float) $entry->fresh()->credit_amount);
    }


    public function test_client_reassignment_cannot_leave_receipts_on_the_old_clients_project(): void
    {
        $project = \App\Models\Project::forceCreate(['project_number' => 'OLD-PROJECT', 'name' => 'Old project',
            'client_id' => $this->client->id, 'show_client_portal' => true]);
        $invoice = $this->invoice(['project_id' => $project->id, 'show_client_portal' => true]);
        $new = Client::create(['client_number' => 'PROJECT-NEW', 'company_name' => 'New account']);
        $account = CashflowAccount::create(['account_name' => 'Project receipt bank', 'currency' => 'INR']);
        $entry = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Project receipt',
            'transaction_type' => 'credit', 'credit_amount' => 25, 'currency' => 'INR', 'account_id' => $account->id,
            'client_id' => $this->client->id, 'project_id' => $project->id, 'sales_invoice_id' => $invoice->id,
            'accounting_status' => 'booked']);
        $this->put(route('sales-invoices.update', $invoice), $this->payload($invoice,
            ['client_id' => $new->id, 'project_id' => $project->id]))->assertSessionHasErrors('project_id');
        $this->assertSame($this->client->id, $invoice->fresh()->client_id);
        $this->assertSame($project->id, $entry->fresh()->project_id);
        $this->put(route('sales-invoices.update', $invoice), $this->payload($invoice,
            ['client_id' => $new->id, 'project_id' => null]))->assertSessionHasNoErrors();
        $this->assertNull($entry->fresh()->project_id);
        $this->assertSame($new->id, $entry->fresh()->client_id);
        $this->assertCount(0, \App\Services\ProjectReceipts::forClient($this->client->id));
    }


    public function test_round_trip_currency_edits_restore_conversion_receipts_at_the_recorded_rate(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'PI-FX-ROUNDTRIP', 'amount_paid' => 10]);
        $account = CashflowAccount::create(['account_name' => 'Round trip bank', 'currency' => 'INR']);
        CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Receipt', 'transaction_type' => 'credit',
            'credit_amount' => 30, 'currency' => 'INR', 'account_id' => $account->id, 'client_id' => $this->client->id,
            'sales_invoice_id' => $pi->id]);
        $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
            'transfer_received' => 40])->assertSessionHasNoErrors();
        $cash = SalesInvoice::where('source_proforma_id', $pi->id)->firstOrFail();
        $item = $cash->items()->firstOrFail();
        $this->put(route('sales-invoices.update', $cash), $this->payload($cash, ['currency' => 'USD', 'gst_type' => 'none',
            'payment_reassignment_rate' => 0.01, 'items' => [['id' => $item->id, 'product_name' => 'Cash',
                'quantity' => 1, 'unit' => 'lot', 'unit_price' => 0.4, 'gst_percent' => 0]]]))->assertSessionHasNoErrors();
        $cash->refresh();
        $this->put(route('sales-invoices.update', $cash), $this->payload($cash, ['currency' => 'INR', 'gst_type' => 'none',
            'payment_reassignment_rate' => 90, 'items' => [['id' => $item->id, 'product_name' => 'Cash',
                'quantity' => 1, 'unit' => 'lot', 'unit_price' => 36, 'gst_percent' => 0]]]))->assertSessionHasNoErrors();
        $this->assertSame(36.0, $cash->fresh()->receivedAmount());
        $this->assertEqualsWithDelta(0.9, (float) $cash->fresh()->conversion_source_rate, 0.0000001);
        $this->delete(route('sales-invoices.destroy', $cash))->assertSessionHasNoErrors();
        $this->assertSame(40.0, $pi->fresh()->receivedAmount());
    }

    public function test_legacy_backfill_does_not_invent_a_rate_for_different_currency_conversions(): void
    {
        $migration = require database_path('migrations/2026_11_05_121000_track_sales_tax_conversion_reservations.php');
        $migration->down();
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'LEGACY-PI',
            'cash_converted_base_amount' => 40, 'cash_converted_total_amount' => 40]);
        $tax = $this->invoice(['invoice_type' => 'tax', 'invoice_number' => 'LEGACY-TAX', 'currency' => 'USD',
            'source_proforma_id' => $pi->id, 'total_amount' => 60]);
        $pi->forceFill(['converted_invoice_id' => $tax->id])->save();
        $migration->up();
        $this->assertSame(60.0, (float) $pi->fresh()->tax_converted_total_amount);
        $this->assertSame(60.0, (float) $pi->fresh()->tax_converted_base_amount);
        $this->assertNull($tax->fresh()->conversion_source_rate);
        $this->put(route('sales-invoices.update', $tax), $this->payload($tax, ['currency' => 'RMB', 'payment_reassignment_rate' => 2]))
            ->assertSessionHasErrors('invoice');
        $this->delete(route('sales-invoices.destroy', $tax))->assertSessionHasErrors('invoice');
        $this->assertDatabaseHas('sales_invoices', ['id' => $tax->id]);
    }

    public function test_quick_cashflow_cannot_link_to_a_deleted_sales_invoice(): void
    {
        $invoice = $this->invoice();
        $account = CashflowAccount::create(['account_name' => 'Quick fixture bank', 'currency' => 'INR']);
        $this->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $this->post(route('cashflows.quickStore'), ['entry_date' => now()->toDateString(), 'particular' => 'Late receipt',
            'sales_invoice_id' => $invoice->id, 'transaction_type' => 'credit', 'amount' => 10, 'currency' => 'INR',
            'account_id' => $account->id, 'related_party_type' => 'client', 'client_id' => $this->client->id])
            ->assertSessionHasErrors('sales_invoice_id');
        $this->assertDatabaseMissing('cashflow_entries', ['sales_invoice_id' => $invoice->id]);
    }

    public function test_stale_invoice_page_receipt_does_not_use_the_previous_client_or_currency(): void
    {
        $invoice = $this->invoice();
        $account = CashflowAccount::create(['account_name' => 'Stale receipt bank', 'currency' => 'INR']);
        $new = Client::create(['client_number' => 'STALE-NEW', 'company_name' => 'New client']);
        // Simulate a receipt request bound before another operator edited the invoice.
        \Illuminate\Support\Facades\DB::table('sales_invoices')->where('id', $invoice->id)
            ->update(['client_id' => $new->id, 'client_company_name' => $new->company_name, 'currency' => 'USD']);
        $request = \Illuminate\Http\Request::create('/fixture', 'POST', ['amount' => 10,
            'entry_date' => now()->toDateString(), 'account_id' => $account->id, 'accounting_status' => 'booked',
            'particular' => 'Stale receipt']);
        try {
            (new \App\Http\Controllers\SalesInvoiceController)->recordPayment($request, $invoice);
            $this->fail('A stale receipt must not be recorded against changed invoice details.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertDatabaseMissing('cashflow_entries', ['sales_invoice_id' => $invoice->id]);
    }

    public function test_deleting_an_invoice_detaches_shipment_expense_without_offsetting_it(): void
    {
        $invoice = $this->invoice();
        $account = CashflowAccount::create(['account_name' => 'Freight fixture bank', 'currency' => 'INR']);
        $shipment = \App\Models\Shipment::create(['shipment_number' => 'EXP-SHIP', 'identity_name' => 'Fictional shipment',
            'sales_invoice_id' => $invoice->id, 'client_id' => $this->client->id]);
        $expense = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Freight expense',
            'transaction_type' => 'debit', 'debit_amount' => 25, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id]);
        $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
            'amount' => 25, 'currency' => 'INR', 'amount_in_inr' => 25, 'paid_account_id' => $account->id,
            'cashflow_entry_id' => $expense->id]);
        $receipt = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Customer receipt',
            'transaction_type' => 'credit', 'credit_amount' => 50, 'currency' => 'INR',
            'account_id' => $account->id, 'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id]);
        CashflowLedger::recalculateAccount($account->id);
        $this->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $this->assertNull($expense->fresh()->sales_invoice_id);
        $this->assertSame($expense->id, (int) $cost->fresh()->cashflow_entry_id);
        $this->assertSame(25.0, (float) $expense->fresh()->debit_amount);
        $this->assertSame(-25.0, (float) $account->fresh()->current_balance);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->count());
        $this->assertSame($receipt->id, (int) \Illuminate\Support\Facades\DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->value('original_entry_id'));
    }

    public function test_shipment_cost_sync_does_not_apply_operational_expenditure_as_a_customer_receipt(): void
    {
        $invoice = $this->invoice();
        $account = CashflowAccount::create(['account_name' => 'New freight bank', 'currency' => 'INR']);
        $shipment = \App\Models\Shipment::create(['shipment_number' => 'EXP-NEW', 'identity_name' => 'Fictional shipment',
            'sales_invoice_id' => $invoice->id, 'client_id' => $this->client->id]);
        $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
            'amount' => 25, 'currency' => 'INR', 'amount_in_inr' => 25, 'paid_account_id' => $account->id]);
        $id = \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\ShipmentCostCashflowSync::class)->sync($cost));
        $this->assertNotNull($id);
        $this->assertNull(CashflowEntry::findOrFail($id)->sales_invoice_id);
        $this->assertSame(0.0, $invoice->fresh()->receivedAmount());
        $this->assertSame(-25.0, (float) $account->fresh()->current_balance);
    }

    public function test_customer_statements_and_summary_do_not_treat_a_synced_shipment_cost_as_a_refund(): void
    {
        $invoice = $this->invoice(['show_client_portal' => true]);
        $account = CashflowAccount::create(['account_name' => 'Statement freight bank', 'currency' => 'INR']);
        $shipment = \App\Models\Shipment::create(['shipment_number' => 'STATEMENT-FREIGHT', 'identity_name' => 'Fixture shipment',
            'sales_invoice_id' => $invoice->id, 'client_id' => $this->client->id]);
        $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
            'amount' => 25, 'currency' => 'INR', 'amount_in_inr' => 25, 'paid_account_id' => $account->id]);
        $expenseId = \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\ShipmentCostCashflowSync::class)->sync($cost));
        CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Customer receipt',
            'transaction_type' => 'credit', 'credit_amount' => 60, 'currency' => 'INR', 'account_id' => $account->id,
            'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id, 'accounting_status' => 'booked']);
        CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Actual customer refund',
            'transaction_type' => 'debit', 'debit_amount' => 10, 'currency' => 'INR', 'account_id' => $account->id,
            'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id, 'accounting_status' => 'booked']);
        CashflowLedger::recalculateAccount($account->id);
        $this->assertNull(CashflowEntry::findOrFail($expenseId)->sales_invoice_id);
        $this->assertSame(50.0, $invoice->fresh()->receivedAmount());
        $statements = app(\App\Services\PartyStatement::class);
        $this->assertSame(50.0, $statements->build('client', $this->client->id, null, null)['totals']['closing']);
        $this->assertSame(50.0, collect($statements->activity('client', null, null)['rows'])->firstWhere('party_id', $this->client->id)['closing']);
        $this->assertSame(50.0, collect(app(\App\Services\ClientAccountSummary::class)->forClient($this->client)['currencies'])
            ->firstWhere('currency', 'INR')['balance_due']);
        $this->assertSame(25.0, (float) $account->fresh()->current_balance, 'The real bank expenditure remains on the ledger.');
    }

    public function test_legacy_expense_links_do_not_change_invoice_and_client_financial_readers(): void
    {
        $invoice = $this->invoice(['show_client_portal' => true]);
        $account = CashflowAccount::create(['account_name' => 'Legacy expense bank', 'currency' => 'INR']);
        $shipment = \App\Models\Shipment::create(['shipment_number' => 'LEGACY-FREIGHT', 'identity_name' => 'Fixture shipment',
            'sales_invoice_id' => $invoice->id, 'client_id' => $this->client->id]);
        $expense = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Legacy freight',
            'transaction_type' => 'debit', 'debit_amount' => 25, 'currency' => 'INR', 'account_id' => $account->id,
            'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id, 'accounting_status' => 'booked']);
        $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
            'amount' => 25, 'currency' => 'INR', 'amount_in_inr' => 25, 'paid_account_id' => $account->id,
            'cashflow_entry_id' => $expense->id]);
        $vendor = \App\Models\Vendor::create(['vendor_number' => 'LEGACY-VENDOR', 'vendor_name' => 'Fixture supplier']);
        $vendorExpense = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Supplier payment',
            'transaction_type' => 'debit', 'debit_amount' => 15, 'currency' => 'INR', 'account_id' => $account->id,
            'vendor_id' => $vendor->id, 'client_id' => $this->client->id, 'accounting_status' => 'booked']);
        $vendorPayment = \App\Models\VendorPaymentEntry::create(['vendor_id' => $vendor->id, 'cashflow_entry_id' => $vendorExpense->id,
            'transaction_date' => now()->toDateString(), 'transaction_type' => 'debit', 'particular' => 'Supplier payment']);
        $allocation = $vendorExpense->allocations()->create(['sales_invoice_id' => $invoice->id, 'amount' => 15,
            'document_amount' => 15, 'currency' => 'INR', 'document_currency' => 'INR']);
        CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Real receipt',
            'transaction_type' => 'credit', 'credit_amount' => 60, 'currency' => 'INR', 'account_id' => $account->id,
            'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id, 'accounting_status' => 'booked']);
        CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Real customer refund',
            'transaction_type' => 'debit', 'debit_amount' => 10, 'currency' => 'INR', 'account_id' => $account->id,
            'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id, 'accounting_status' => 'booked']);
        CashflowLedger::recalculateAccount($account->id);
        foreach ([$invoice->fresh(), $invoice->fresh()->load('payments', 'cashflowAllocations'),
            SalesInvoice::withReceived()->findOrFail($invoice->id)] as $read) {
            $this->assertSame(50.0, $read->receivedAmount());
        }
        $this->assertSame(50.0, $invoice->fresh()->clientPortalReceivedAmount());
        $this->assertSame(50.0, SalesInvoice::withClientPortalReceived()->findOrFail($invoice->id)->clientPortalReceivedAmount());
        $this->assertSame(50.0, (float) SalesInvoice::whereKey($invoice->id)
            ->selectRaw(SalesInvoice::receivedSql().' as received')->firstOrFail()->received);
        $statements = app(\App\Services\PartyStatement::class);
        $this->assertSame(50.0, $statements->build('client', $this->client->id, null, null)['totals']['closing']);
        $this->assertSame(50.0, $statements->build('client', $this->client->id, null, null,
            ['currency' => 'INR', 'client_portal' => true])['totals']['closing']);
        $this->assertSame(50.0, collect(app(\App\Services\ClientAccountSummary::class)->forClient($this->client)['currencies'])
            ->firstWhere('currency', 'INR')['balance_due']);
        $this->assertSame(10.0, (float) $account->fresh()->current_balance);
        $this->assertSame($expense->id, (int) $cost->fresh()->cashflow_entry_id);
        $this->assertSame($vendorExpense->id, (int) $vendorPayment->fresh()->cashflow_entry_id);
        $this->assertDatabaseHas('cashflow_allocations', ['id' => $allocation->id, 'sales_invoice_id' => $invoice->id]);
        $snapshot = app(\App\Services\SalesInvoiceChangeAudit::class)->snapshot($invoice);
        $this->assertContains($expense->id, array_column($snapshot['payments'], 'id'), 'Audit retains the legacy expense link.');
        $this->assertContains($allocation->id, array_column($snapshot['allocations'], 'id'), 'Audit retains the legacy allocation.');
    }

    public function test_cash_and_tax_conversions_transfer_customer_receipts_not_operational_expenses(): void
    {
        foreach (['cash', 'tax'] as $kind) {
            $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'EXP-SOURCE-'.strtoupper($kind)]);
            $account = CashflowAccount::create(['account_name' => 'Conversion bank '.$kind, 'currency' => 'INR']);
            $vendor = \App\Models\Vendor::create(['vendor_number' => 'CONV-'.strtoupper($kind), 'vendor_name' => 'Fixture supplier']);
            $shipment = \App\Models\Shipment::create(['shipment_number' => 'CONV-'.strtoupper($kind), 'identity_name' => 'Fixture shipment',
                'sales_invoice_id' => $pi->id, 'client_id' => $this->client->id]);
            $directExpense = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Freight expense',
                'transaction_type' => 'debit', 'debit_amount' => 25, 'currency' => 'INR', 'account_id' => $account->id,
                'client_id' => $this->client->id, 'sales_invoice_id' => $pi->id]);
            $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
                'amount' => 25, 'currency' => 'INR', 'amount_in_inr' => 25, 'paid_account_id' => $account->id,
                'cashflow_entry_id' => $directExpense->id]);
            $vendorExpense = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Vendor expense',
                'transaction_type' => 'debit', 'debit_amount' => 15, 'currency' => 'INR', 'account_id' => $account->id,
                'vendor_id' => $vendor->id]);
            \App\Models\VendorPaymentEntry::create(['vendor_id' => $vendor->id, 'cashflow_entry_id' => $vendorExpense->id,
                'transaction_date' => now()->toDateString(), 'transaction_type' => 'debit', 'particular' => 'Vendor expense']);
            $expenseSlice = $vendorExpense->allocations()->create(['sales_invoice_id' => $pi->id, 'amount' => 15,
                'document_amount' => 15, 'currency' => 'INR', 'document_currency' => 'INR']);
            $receipt = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Customer receipt',
                'transaction_type' => 'credit', 'credit_amount' => 40, 'currency' => 'INR', 'account_id' => $account->id,
                'client_id' => $this->client->id, 'sales_invoice_id' => $pi->id]);
            CashflowLedger::recalculateAccount($account->id);
            if ($kind === 'cash') {
                $this->post(route('sales-invoices.convert-cash', $pi), ['conversion_mode' => 'amount', 'conversion_value' => 40,
                    'transfer_received' => 40])->assertSessionHasNoErrors();
                $child = SalesInvoice::where('source_proforma_id', $pi->id)->firstOrFail();
            } else {
                $this->post(route('sales-invoices.convert', $pi))->assertSessionHasNoErrors();
                $child = $pi->fresh()->convertedInvoice;
            }
            $this->assertSame(40.0, $child->fresh()->receivedAmount());
            $this->assertSame($pi->id, (int) $directExpense->fresh()->sales_invoice_id);
            $this->assertSame($pi->id, (int) $expenseSlice->fresh()->sales_invoice_id);
            $this->assertSame($directExpense->id, (int) $cost->fresh()->cashflow_entry_id);
            $this->assertSame($child->id, (int) $receipt->fresh()->sales_invoice_id);
            $this->assertSame(0.0, (float) $account->fresh()->current_balance);
        }
    }

    public function test_conversion_reversal_does_not_transfer_a_shipment_expense_to_the_source_pi(): void
    {
        $pi = $this->invoice(['invoice_type' => 'proforma', 'invoice_number' => 'EXP-PI']);
        $this->post(route('sales-invoices.convert', $pi))->assertSessionHasNoErrors();
        $tax = $pi->fresh()->convertedInvoice;
        $account = CashflowAccount::create(['account_name' => 'Conversion expense bank', 'currency' => 'INR']);
        $shipment = \App\Models\Shipment::create(['shipment_number' => 'EXP-CONVERSION', 'identity_name' => 'Fictional shipment',
            'sales_invoice_id' => $tax->id, 'client_id' => $this->client->id]);
        $expense = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Freight expense',
            'transaction_type' => 'debit', 'debit_amount' => 25, 'currency' => 'INR', 'account_id' => $account->id,
            'client_id' => $this->client->id, 'sales_invoice_id' => $tax->id]);
        $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
            'amount' => 25, 'currency' => 'INR', 'amount_in_inr' => 25, 'paid_account_id' => $account->id,
            'cashflow_entry_id' => $expense->id]);
        CashflowLedger::recalculateAccount($account->id);
        $this->delete(route('sales-invoices.destroy', $tax))->assertSessionHasNoErrors();
        $this->assertNull($expense->fresh()->sales_invoice_id);
        $this->assertSame($expense->id, (int) $cost->fresh()->cashflow_entry_id);
        $this->assertSame(0.0, $pi->fresh()->receivedAmount());
        $this->assertSame(-25.0, (float) $account->fresh()->current_balance);
    }

    public function test_currency_edit_detaches_a_legacy_shipment_cost_without_treating_it_as_a_payment(): void
    {
        $invoice = $this->invoice();
        $account = CashflowAccount::create(['account_name' => 'FX freight bank', 'currency' => 'INR']);
        $shipment = \App\Models\Shipment::create(['shipment_number' => 'EXP-FX', 'identity_name' => 'Fictional shipment',
            'sales_invoice_id' => $invoice->id, 'client_id' => $this->client->id]);
        $expense = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Freight expense',
            'transaction_type' => 'debit', 'debit_amount' => 25, 'currency' => 'INR', 'account_id' => $account->id,
            'client_id' => $this->client->id, 'sales_invoice_id' => $invoice->id]);
        $cost = \App\Models\ShipmentCost::create(['shipment_id' => $shipment->id, 'cost_head' => 'freight',
            'amount' => 25, 'currency' => 'INR', 'amount_in_inr' => 25, 'paid_account_id' => $account->id,
            'cashflow_entry_id' => $expense->id]);
        CashflowLedger::recalculateAccount($account->id);
        $this->put(route('sales-invoices.update', $invoice), $this->payload($invoice, ['currency' => 'USD']))
            ->assertSessionHasNoErrors();
        $this->assertSame('USD', $invoice->fresh()->currency);
        $this->assertNull($expense->fresh()->sales_invoice_id);
        $this->assertSame('INR', $expense->fresh()->currency);
        $this->assertSame($expense->id, (int) $cost->fresh()->cashflow_entry_id);
        $this->assertSame(-25.0, (float) $account->fresh()->current_balance);
        \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\ShipmentCostCashflowSync::class)->sync($cost->fresh()));
        $this->assertNull($expense->fresh()->sales_invoice_id);
    }

    public function test_a_shared_vendor_expense_allocation_is_detached_without_touching_its_other_slices(): void
    {
        $invoice = $this->invoice();
        $other = $this->invoice(['invoice_number' => 'EXP-OTHER']);
        $vendor = \App\Models\Vendor::create(['vendor_number' => 'V-EXP', 'vendor_name' => 'Fictional supplier']);
        $account = CashflowAccount::create(['account_name' => 'Vendor expense bank', 'currency' => 'INR']);
        $expense = CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Supplier expense',
            'transaction_type' => 'debit', 'debit_amount' => 25, 'currency' => 'INR',
            'account_id' => $account->id, 'vendor_id' => $vendor->id, 'related_party_type' => 'vendor']);
        $payment = \App\Models\VendorPaymentEntry::create(['vendor_id' => $vendor->id, 'cashflow_entry_id' => $expense->id,
            'transaction_date' => now()->toDateString(), 'transaction_type' => 'debit', 'particular' => 'Supplier expense']);
        $first = $expense->allocations()->create(['sales_invoice_id' => $invoice->id, 'amount' => 10,
            'document_amount' => 10, 'currency' => 'INR', 'document_currency' => 'INR']);
        $second = $expense->allocations()->create(['sales_invoice_id' => $other->id, 'amount' => 15,
            'document_amount' => 15, 'currency' => 'INR', 'document_currency' => 'INR']);
        CashflowLedger::recalculateAccount($account->id);
        $this->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('cashflow_allocations', ['id' => $first->id]);
        $this->assertDatabaseHas('cashflow_allocations', ['id' => $second->id, 'sales_invoice_id' => $other->id]);
        $this->assertSame($expense->id, (int) $payment->fresh()->cashflow_entry_id);
        $this->assertSame(-25.0, (float) $account->fresh()->current_balance);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('invoice_payment_reversals')->where('invoice_id', $invoice->id)->count());
    }

    public function test_note_card_shows_currency_reassignment_even_when_the_amount_is_numerically_unchanged(): void
    {
        $invoice = $this->invoice();
        SalesInvoiceNote::create(['sales_invoice_id' => $invoice->id, 'number' => 'ONE-FX-NOTE', 'kind' => 'credit',
            'note_date' => now()->toDateString(), 'reason' => 'Fictional note', 'subtotal' => 10,
            'total' => 10, 'status' => 'issued']);
        $this->put(route('sales-invoices.update', $invoice), $this->payload($invoice,
            ['currency' => 'USD', 'payment_reassignment_rate' => 1]))->assertSessionHasNoErrors();
        $this->get(route('sales-invoices.show', $invoice))->assertOk()->assertSee('ONE-FX-NOTE')
            ->assertSee('applied as $10');
    }

    public function test_removing_a_sent_invoice_line_detaches_packing_source_but_keeps_physical_evidence(): void
    {
        $invoice = $this->invoice();
        $line = $invoice->items()->firstOrFail();
        $list = \App\Models\PackagingList::create(['packing_number' => 'PACK-EDIT', 'packing_date' => now()->toDateString(),
            'from_name' => 'Seller', 'bill_to_name' => 'Buyer', 'ship_to_name' => 'Buyer', 'sales_invoice_id' => $invoice->id]);
        $carton = $list->cartons()->create([]);
        $packed = $carton->items()->create(['source_type' => 'sales_invoice', 'source_item_id' => $line->id,
            'source_quantity' => 1, 'item_description' => 'Packed carton', 'total_quantity' => 1, 'unit' => 'pcs']);
        $unrelated = $carton->items()->create(['source_type' => 'purchase_invoice', 'source_item_id' => $line->id,
            'item_description' => 'Other purchase item', 'total_quantity' => 2, 'unit' => 'pcs']);
        $this->put(route('sales-invoices.update', $invoice), $this->payload($invoice))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('sales_invoice_items', ['id' => $line->id]);
        $this->assertDatabaseHas('packaging_list_items', ['id' => $packed->id, 'source_type' => null,
            'source_item_id' => null, 'item_description' => 'Packed carton', 'total_quantity' => 1]);
        $this->assertDatabaseHas('packaging_list_items', ['id' => $unrelated->id, 'source_type' => 'purchase_invoice', 'source_item_id' => $line->id]);
        $audit = AuditLog::where('event', 'sales-invoices.updated')->where('auditable_id', $invoice->id)->firstOrFail();
        $this->assertSame($packed->id, data_get($audit->context, 'before.packaging_items.0.id'));
    }

    public function test_stale_shipment_and_packing_forms_cannot_restore_deleted_invoice_links(): void
    {
        $invoice = $this->invoice();
        $line = $invoice->items()->firstOrFail();
        $this->delete(route('sales-invoices.destroy', $invoice))->assertSessionHasNoErrors();
        $this->post(route('shipments.store'), ['shipment_number' => 'STALE-SHIP', 'identity_name' => 'Fictional shipment',
            'shipment_type' => 'domestic', 'status' => 'planning', 'currency' => 'INR', 'cost_borne_by' => 'misspack',
            'sales_invoice_id' => $invoice->id])->assertSessionHasErrors('sales_invoice_id');
        $this->assertDatabaseMissing('shipments', ['shipment_number' => 'STALE-SHIP']);
        $this->post(route('packaging-lists.store'), [
            'packing_number' => 'MP/PL/26-27/991', 'packing_date' => now()->toDateString(), 'transport_mode' => 'road', 'status' => 'draft',
            'source_type' => 'sales_invoice', 'source_id' => $invoice->id,
            'from_name' => 'Seller', 'bill_to_name' => 'Buyer', 'ship_to_name' => 'Buyer',
            'cartons' => [['packing_mode' => 'grouped', 'carton_type' => 'box', 'carton_count' => 1,
                'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 10, 'net_weight_per_carton' => 2, 'gross_weight_per_carton' => 3,
                'items' => [['source_type' => 'sales_invoice', 'source_item_id' => $line->id,
                    'item_description' => 'Cartons', 'quantity_per_carton' => 1, 'total_quantity' => 1, 'unit' => 'pcs']]]],
        ])->assertSessionHasErrors('source_id');
        $this->assertDatabaseMissing('packaging_lists', ['packing_number' => 'MP/PL/26-27/991']);
    }

}

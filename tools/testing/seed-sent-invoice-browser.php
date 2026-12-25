<?php

/** Fictional invoice fixtures. Never use a live database or storage. */
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\CashflowAccount;
use App\Models\CashflowEntry;
use App\Models\Client;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceEInvoice;
use App\Models\SalesInvoiceNote;
use App\Models\User;
use App\Services\CashflowLedger;
use Illuminate\Support\Facades\DB;

$work = realpath(base_path('.work'));
$database = realpath((string) DB::connection()->getDatabaseName());
$storage = realpath(storage_path());
$password = getenv('SENT_INVOICE_BROWSER_PASSWORD');
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'sqlite' || ! $work || ! $database
    || ! str_starts_with($database, $work.DIRECTORY_SEPARATOR) || ! $storage || ! str_starts_with($storage, $work.DIRECTORY_SEPARATOR)
    || ! is_string($password) || strlen($password) < 12) {
    throw new LogicException('Use a disposable SQLite database and storage under .work with a fictional password.');
}
$user = User::create(['name' => 'Invoice Browser Operator', 'email' => 'sent-invoice-browser@example.test',
    'password' => $password, 'role' => 'admin', 'access_profile' => 'full']);
$client = Client::create(['client_number' => 'BROWSER-INVOICE-CLIENT', 'company_name' => 'Fictional Invoice Client']);
$account = CashflowAccount::create(['account_name' => 'Fictional Invoice Bank', 'currency' => 'INR', 'opening_balance' => 0]);
$makeInvoice = function (string $number, array $extra = []) use ($client): SalesInvoice {
    $invoice = SalesInvoice::create(array_merge(['invoice_number' => $number, 'invoice_type' => 'tax', 'status' => 'sent',
        'sent_at' => now(), 'invoice_date' => now()->toDateString(), 'client_id' => $client->id,
        'client_company_name' => $client->company_name, 'currency' => 'INR', 'gst_type' => 'export',
        'subtotal' => 100, 'taxable_amount' => 100, 'total_amount' => 100, 'balance_amount' => 100,
        'show_client_portal' => true], $extra));
    $invoice->items()->create(['product_name' => 'Fictional carton', 'quantity' => 1, 'unit' => 'pcs',
        'unit_price' => 100, 'gross_amount' => 100, 'taxable_amount' => 100, 'line_total' => 100, 'gst_percent' => 0]);
    return $invoice;
};
$fixtures = [];
foreach (['1440', '768', '390', '320'] as $width) {
    $invoice = $makeInvoice('BROWSER-SENT-'.$width, ['amount_paid' => 5]);
    $item = $invoice->items()->firstOrFail();
    CashflowEntry::create(['entry_date' => now()->toDateString(), 'particular' => 'Fictional invoice receipt',
        'transaction_type' => 'credit', 'credit_amount' => 30, 'currency' => 'INR', 'account_id' => $account->id,
        'client_id' => $client->id, 'sales_invoice_id' => $invoice->id, 'accounting_status' => 'booked']);
    SalesInvoiceNote::create(['sales_invoice_id' => $invoice->id, 'number' => 'BROWSER-CN-'.$width,
        'kind' => 'credit', 'note_date' => now()->toDateString(), 'reason' => 'Fictional correction',
        'subtotal' => 10, 'total' => 10, 'status' => 'issued']);
    $fixtures[$width] = ['id' => $invoice->id, 'item_id' => $item->id, 'number' => $invoice->invoice_number];
}
$pi = $makeInvoice('BROWSER-PI', ['invoice_type' => 'proforma', 'cash_converted_base_amount' => 40,
    'cash_converted_total_amount' => 40, 'balance_amount' => 60]);
$cash = $makeInvoice('BROWSER-CASH', ['invoice_type' => 'cash', 'gst_type' => 'none', 'source_proforma_id' => $pi->id,
    'conversion_base_amount' => 40, 'conversion_total_amount' => 40, 'conversion_source_rate' => 1,
    'subtotal' => 40, 'taxable_amount' => 40, 'total_amount' => 40, 'balance_amount' => 30, 'amount_paid' => 10]);
$fixtures['conversion'] = ['pi' => $pi->id, 'cash' => $cash->id];
$registered = $makeInvoice('BROWSER-REGISTERED');
SalesInvoiceEInvoice::create(['sales_invoice_id' => $registered->id, 'status' => 'registered', 'provider' => 'manual',
    'irn' => str_repeat('A', 64), 'ack_date' => now()]);
$pending = $makeInvoice('BROWSER-UNCONFIRMED');
SalesInvoiceEInvoice::create(['sales_invoice_id' => $pending->id, 'status' => 'submitting', 'provider' => 'http',
    'gateway_finished_at' => now()->subMinutes(6), 'error' => 'Gateway response unconfirmed',
    'request_payload' => ['DocDtls' => ['No' => $pending->invoice_number]]]);
$inflight = $makeInvoice('BROWSER-IN-FLIGHT');
SalesInvoiceEInvoice::create(['sales_invoice_id' => $inflight->id, 'status' => 'submitting', 'provider' => 'http',
    'request_payload' => ['DocDtls' => ['No' => $inflight->invoice_number]]]);
$fixtures['registered'] = $registered->id;
$fixtures['unconfirmed'] = $pending->id;
$fixtures['inflight'] = $inflight->id;
CashflowLedger::recalculateAccount($account->id);
file_put_contents($work.'/sent-invoice-browser-fixture.json', json_encode($fixtures, JSON_THROW_ON_ERROR));
echo "Seeded fictional sent invoices, receipts, notes, conversions and IRN states.\n";

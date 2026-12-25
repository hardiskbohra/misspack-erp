<?php

// Started only by the disposable MySQL sent-invoice receipt race tests.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = \Illuminate\Support\Facades\DB::connection();
if (! app()->environment('testing') || $db->getDriverName() !== 'mysql' || ! str_ends_with($db->getDatabaseName(), '_test')) {
    throw new LogicException('Use only a disposable MySQL *_test database.');
}
[$script, $mode, $invoiceId, $userId, $accountId, $clientId] = $argv;
\Illuminate\Support\Facades\Auth::loginUsingId((int) $userId);
$invoice = \App\Models\SalesInvoice::findOrFail((int) $invoiceId);
$data = ['entry_date' => '2026-10-25', 'particular' => 'Concurrent fictional receipt',
    'transaction_type' => 'credit', 'amount' => 10, 'currency' => 'INR', 'account_id' => (int) $accountId,
    'related_party_type' => 'client', 'client_id' => (int) $clientId, 'sales_invoice_id' => (int) $invoiceId,
    'accounting_status' => 'booked'];
$request = \Illuminate\Http\Request::create('/fixture', 'POST', $data);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
try {
    if ($mode === 'quick') {
        app(\App\Http\Controllers\CashflowController::class)->quickStore($request);
    } elseif ($mode === 'invoice') {
        app(\App\Http\Controllers\SalesInvoiceController::class)->recordPayment($request, $invoice);
    } else {
        throw new LogicException('Unknown fixture mode.');
    }
    fwrite(STDOUT, "RECORDED\n");
} catch (\Illuminate\Validation\ValidationException $error) {
    fwrite(STDOUT, "REJECTED\n");
}

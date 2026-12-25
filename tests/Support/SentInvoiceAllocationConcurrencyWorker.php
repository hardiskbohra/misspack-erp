<?php

// Started only against a disposable MySQL *_test database by the race test.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = \Illuminate\Support\Facades\DB::connection();
if (! app()->environment('testing') || $db->getDriverName() !== 'mysql' || ! str_ends_with($db->getDatabaseName(), '_test')) {
    throw new LogicException('Use only a disposable MySQL *_test database.');
}
$invoiceId = (int) $argv[1];
$entry = \App\Models\CashflowEntry::findOrFail((int) $argv[2]);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
try {
    \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\CashflowAllocations::class)->sync($entry, [[
        'sales_invoice_id' => $invoiceId, 'amount' => 20, 'document_amount' => 20,
    ]]));
    fwrite(STDOUT, "ALLOCATED\n");
} catch (\Illuminate\Validation\ValidationException $error) {
    fwrite(STDOUT, "MISSING\n");
}

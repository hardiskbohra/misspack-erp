<?php

// Started only against a disposable MySQL *_test database by the source-link race test.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = \Illuminate\Support\Facades\DB::connection();
if (! app()->environment('testing') || $db->getDriverName() !== 'mysql' || ! str_ends_with($db->getDatabaseName(), '_test')) {
    throw new LogicException('Use only a disposable MySQL *_test database.');
}
$invoiceId = (int) $argv[1];
$itemId = (int) $argv[2];
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
try {
    \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\SalesInvoiceLinkGuard::class)->lockPackingSources([
        'source_type' => 'sales_invoice', 'source_id' => $invoiceId,
        'cartons' => [['items' => [['source_type' => 'sales_invoice', 'source_item_id' => $itemId]]]],
    ]));
    fwrite(STDOUT, "LINKABLE\n");
} catch (\Illuminate\Validation\ValidationException $error) {
    fwrite(STDOUT, "MISSING\n");
}

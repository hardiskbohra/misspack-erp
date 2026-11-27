<?php

// Started only by the disposable MySQL invoice-deletion concurrency test.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = \Illuminate\Support\Facades\DB::connection();
if (! app()->environment('testing') || $db->getDriverName() !== 'mysql' || ! str_ends_with($db->getDatabaseName(), '_test')) {
    throw new LogicException('Use only a disposable MySQL *_test database.');
}
\Illuminate\Support\Facades\Auth::loginUsingId((int) $argv[2]);
$invoice = \App\Models\SalesInvoice::findOrFail((int) $argv[1]);
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
try {
    (new \App\Http\Controllers\SalesInvoiceController)->destroy($invoice);
    fwrite(STDOUT, "DELETED\n");
} catch (\Illuminate\Database\Eloquent\ModelNotFoundException $error) {
    fwrite(STDOUT, "ALREADY_DELETED\n");
}

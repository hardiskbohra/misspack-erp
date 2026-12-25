<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoice_e_invoices', function (Blueprint $table) {
            // NULL means this process has not durably recorded its HTTP result.
            // It is deliberately not inferred from elapsed time.
            $table->timestamp('gateway_finished_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('sales_invoice_e_invoices')->where('status', 'submitting')->exists()) {
            throw new RuntimeException('Unconfirmed e-invoice submissions exist. Reconcile them before removing gateway completion evidence.');
        }
        Schema::table('sales_invoice_e_invoices', fn (Blueprint $table) => $table->dropColumn('gateway_finished_at'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoice_notes', function (Blueprint $table) {
            // Issued paper stays in its original identity and currency. The
            // application can be translated if the parent changes currency.
            $table->json('invoice_snapshot')->nullable();
            $table->decimal('applied_amount', 18, 3)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('sales_invoice_notes')->whereNotNull('invoice_snapshot')
            ->orWhereNotNull('applied_amount')->exists()) {
            throw new RuntimeException('Issued note snapshots or applications exist. Restore a consistent backup rather than discarding them.');
        }
        Schema::table('sales_invoice_notes', function (Blueprint $table) {
            $table->dropColumn(['invoice_snapshot', 'applied_amount']);
        });
    }
};

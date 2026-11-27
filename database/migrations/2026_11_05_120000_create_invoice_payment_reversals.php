<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_payment_reversals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('original_entry_id')->constrained('cashflow_entries')->restrictOnDelete();
            $table->foreignId('reversal_entry_id')->unique()->constrained('cashflow_entries')->restrictOnDelete();
            $table->decimal('amount', 18, 3);
            // Historical identifiers only: the original invoice is permanently deleted.
            $table->unsignedBigInteger('invoice_id');
            $table->string('invoice_number');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['original_entry_id', 'invoice_id']);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('invoice_payment_reversals')->exists()) {
            throw new RuntimeException('Invoice payment reversals exist. Restore from a backup rather than discarding ledger history.');
        }
        Schema::dropIfExists('invoice_payment_reversals');
    }
};

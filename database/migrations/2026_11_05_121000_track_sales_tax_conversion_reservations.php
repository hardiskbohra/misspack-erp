<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            // Source-currency value already represented by the surviving tax
            // invoice, distinct from cash portions. A PI can then reopen one
            // deleted cash portion without counting the tax portion twice.
            $table->decimal('tax_converted_base_amount', 16, 3)->default(0);
            $table->decimal('tax_converted_total_amount', 16, 3)->default(0);
            // Child-currency units per one current source-PI currency unit.
            $table->decimal('conversion_source_rate', 20, 9)->nullable();
        });
        $parents = DB::table('sales_invoices as pi')
            ->join('sales_invoices as child', 'child.id', '=', 'pi.converted_invoice_id')
            ->where('pi.invoice_type', 'proforma')->where('child.invoice_type', 'tax')
            ->select('pi.*', 'child.id as child_id', 'child.currency as child_currency')->orderBy('pi.id')->get();
        foreach ($parents as $pi) {
            $base = max((float) $pi->total_amount - (float) $pi->cgst_amount - (float) $pi->sgst_amount - (float) $pi->igst_amount, 0);
            DB::table('sales_invoices')->where('id', $pi->id)->update([
                'tax_converted_base_amount' => round(max($base - (float) $pi->cash_converted_base_amount, 0), 3),
                'tax_converted_total_amount' => round(max((float) $pi->total_amount - (float) $pi->cash_converted_total_amount, 0), 3),
            ]);
            if (strtoupper((string) ($pi->currency ?: 'INR')) === strtoupper((string) ($pi->child_currency ?: 'INR'))) {
                DB::table('sales_invoices')->where('id', $pi->child_id)->update(['conversion_source_rate' => 1]);
            }
        }
        // Older edits could leave a child in a different currency. There is no
        // defensible rate to reconstruct from the totals alone; leave it null
        // so Accounts must reconcile it instead of silently assuming 1:1.
        $children = DB::table('sales_invoices as child')
            ->join('sales_invoices as pi', 'pi.id', '=', 'child.source_proforma_id')
            ->whereNull('child.conversion_source_rate')
            ->select('child.id', 'child.currency as child_currency', 'pi.currency as source_currency')->get();
        foreach ($children as $child) {
            if (strtoupper((string) ($child->child_currency ?: 'INR')) === strtoupper((string) ($child->source_currency ?: 'INR'))) {
                DB::table('sales_invoices')->where('id', $child->id)->update(['conversion_source_rate' => 1]);
            }
        }
    }

    public function down(): void
    {
        if (DB::table('sales_invoices')->where('tax_converted_total_amount', '>', 0)
            ->orWhereNotNull('conversion_source_rate')->exists()) {
            throw new RuntimeException('Sales conversion reservations exist. Restore a consistent backup rather than discarding them.');
        }
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropColumn(['tax_converted_base_amount', 'tax_converted_total_amount', 'conversion_source_rate']);
        });
    }
};

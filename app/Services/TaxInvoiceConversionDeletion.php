<?php

namespace App\Services;

use App\Models\SalesInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Undo a PI-to-tax conversion and reopen the original PI, never offset the bank. */
class TaxInvoiceConversionDeletion
{
    public function delete(SalesInvoice $invoice, int $sourceId): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $sourceId) {
            $sourceProject = (int) SalesInvoice::whereKey($sourceId)->value('project_id');
            app(ProjectProducts::class)->prepareSalesChange([$sourceProject, (int) $invoice->project_id]);
            $pi = SalesInvoice::whereKey($sourceId)->lockForUpdate()->firstOrFail();
            $tax = SalesInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($pi->invoice_type !== 'proforma' || $tax->invoice_type !== 'tax'
                || (int) $pi->converted_invoice_id !== (int) $tax->id || $pi->status === 'cancelled'
                || ((int) $tax->source_proforma_id && (int) $tax->source_proforma_id !== (int) $pi->id)) {
                throw ValidationException::withMessages(['invoice' => 'The conversion family changed or the original PI is unavailable. Reload and ask Accounts to review it.']);
            }
            app(SalesInvoiceAdjustment::class)->assertDeletable($tax);
            if (Schema::hasColumn('sales_invoices', 'tax_converted_total_amount')) {
                if ((float) $pi->tax_converted_total_amount <= 0
                    || (float) $pi->tax_converted_total_amount + (float) $pi->cash_converted_total_amount > (float) $pi->total_amount + 0.0005
                    || (float) $pi->tax_converted_base_amount + (float) $pi->cash_converted_base_amount > $pi->cashConvertibleTotal() + 0.0005) {
                    throw ValidationException::withMessages(['invoice' => 'The PI conversion reservation does not reconcile. Ask Accounts to review it; nothing was changed.']);
                }
            }
            $audit = app(SalesInvoiceChangeAudit::class);
            $snapshot = $audit->snapshot($tax);
            $snapshot['pi_before'] = $pi->getAttributes();
            unset($snapshot['pi_before']['public_token'], $snapshot['pi_before']['seller_account_number']);
            $snapshot['receipt_transfer'] = app(SalesInvoiceReceiptTransfer::class)->toSource($tax, $pi);
            $pi->converted_invoice_id = null;
            if (Schema::hasColumn('sales_invoices', 'tax_converted_total_amount')) {
                $pi->tax_converted_total_amount = 0;
                $pi->tax_converted_base_amount = 0;
            }
            $pi->balance_amount = $pi->balanceDue();
            if (! $pi->save()) throw new \RuntimeException('The source PI could not be reopened.');
            $links = app(SalesInvoiceDependentLinks::class);
            $snapshot['dependent_links'] = $links->detach($tax, $pi);
            $snapshot['pi_after'] = $pi->getAttributes();
            unset($snapshot['pi_after']['public_token'], $snapshot['pi_after']['seller_account_number']);
            $audit->record('sales-invoices.tax-conversion-deleted', $tax, $snapshot);
            if (! $tax->delete()) throw ValidationException::withMessages(['invoice' => 'The tax invoice could not be deleted. No conversion reversal was saved.']);
            $links->refresh($snapshot['dependent_links'], (int) $pi->project_id);
            return $pi;
        });
    }
}

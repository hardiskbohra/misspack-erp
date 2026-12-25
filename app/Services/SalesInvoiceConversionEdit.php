<?php

namespace App\Services;

use App\Models\SalesInvoice;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Keep a conversion's original source reservation separate from edits to each child. */
class SalesInvoiceConversionEdit
{
    /** Caller holds the PI (if any), invoice and project locks inside a transaction. */
    public function prepare(SalesInvoice $invoice, array &$data, ?float $rate, ?SalesInvoice $source): void
    {
        $isSource = $invoice->invoice_type === 'proforma'
            && ((int) $invoice->converted_invoice_id > 0 || $invoice->hasMonetaryConversions());
        if (! $source && ! $isSource) return;
        if (($data['invoice_type'] ?? $invoice->invoice_type) !== $invoice->invoice_type) {
            throw ValidationException::withMessages(['invoice_type' => 'A linked conversion must keep its document type so its source can be restored correctly.']);
        }
        if ($isSource && ($data['status'] ?? $invoice->status) === 'cancelled') {
            throw ValidationException::withMessages(['status' => 'A source PI with linked conversions cannot be cancelled. Delete it to detach the surviving invoices, or reverse the conversions first.']);
        }
        $oldCurrency = strtoupper((string) ($invoice->currency ?: 'INR'));
        $newCurrency = strtoupper((string) ($data['currency'] ?? $oldCurrency));
        if ($oldCurrency === $newCurrency) return;
        if (! Schema::hasColumn('sales_invoices', 'conversion_source_rate')) {
            throw ValidationException::withMessages(['invoice' => 'Run the pending conversion reservation migration before changing the currency of a linked invoice.']);
        }
        if (! $rate || ! is_finite($rate) || $rate <= 0) {
            throw ValidationException::withMessages(['payment_reassignment_rate' => 'Enter new-currency units per old-currency unit so the conversion and its receipts can be reversed safely.']);
        }
        if ($source) {
            $prior = $this->sourceRate($invoice, $source);
            $data['conversion_source_rate'] = $this->rate($prior * $rate);
            return;
        }

        $children = SalesInvoice::where('source_proforma_id', $invoice->id)->orderBy('id')->lockForUpdate()->get();
        if ($invoice->converted_invoice_id && ! $children->contains('id', $invoice->converted_invoice_id)) {
            $child = SalesInvoice::whereKey($invoice->converted_invoice_id)->lockForUpdate()->first();
            if ($child) $children->push($child);
        }
        $base = $gross = 0.0;
        foreach ($children as $child) {
            if ($child->isCash()) {
                $child->conversion_base_amount = $this->amount((float) $child->conversion_base_amount, $rate);
                $child->conversion_total_amount = $this->amount((float) $child->conversion_total_amount, $rate);
                $base += (float) $child->conversion_base_amount;
                $gross += (float) $child->conversion_total_amount;
            }
            $child->conversion_source_rate = $this->rate($this->sourceRate($child, $invoice) / $rate);
            if (! $child->save()) throw new \RuntimeException('Conversion currency reassignment failed.');
        }
        $data['cash_converted_base_amount'] = round($base, 3);
        $data['cash_converted_total_amount'] = round($gross, 3);
        $data['tax_converted_base_amount'] = $this->amount((float) $invoice->tax_converted_base_amount, $rate);
        $data['tax_converted_total_amount'] = $this->amount((float) $invoice->tax_converted_total_amount, $rate);
    }

    public function assertSourceReconciles(SalesInvoice $invoice): void
    {
        if ($invoice->invoice_type !== 'proforma' || ! $invoice->hasMonetaryConversions()) return;
        $base = (float) $invoice->cash_converted_base_amount + (float) $invoice->tax_converted_base_amount;
        $gross = (float) $invoice->cash_converted_total_amount + (float) $invoice->tax_converted_total_amount;
        if ($base > $invoice->cashConvertibleTotal() + 0.0005 || $gross > (float) $invoice->total_amount + 0.0005) {
            throw ValidationException::withMessages(['items' => 'The edited PI is smaller than its already-converted value. Reverse a conversion or increase the PI; no changes were saved.']);
        }
    }

    private function sourceRate(SalesInvoice $child, SalesInvoice $source): float
    {
        $rate = (float) $child->conversion_source_rate;
        if ($rate > 0 && is_finite($rate)) return $rate;
        if (strtoupper((string) ($child->currency ?: 'INR')) === strtoupper((string) ($source->currency ?: 'INR'))) return 1.0;
        throw ValidationException::withMessages(['invoice' => 'The original conversion exchange rate is missing. Ask Accounts to reconcile it before changing the currency; nothing was saved.']);
    }

    private function amount(float $amount, float $rate): float
    {
        $value = round($amount * $rate, 3);
        if (! is_finite($value) || (abs($amount) >= 0.0005 && abs($value) < 0.001)) {
            throw ValidationException::withMessages(['payment_reassignment_rate' => 'The rate would round a conversion reservation to zero. Use a representable rate; no changes were saved.']);
        }
        return $value;
    }

    private function rate(float $rate): float
    {
        $rounded = round($rate, 9);
        if (! is_finite($rounded) || $rounded <= 0 || $rounded >= 100000000000) {
            throw ValidationException::withMessages(['payment_reassignment_rate' => 'The conversion rate cannot be represented safely; no changes were saved.']);
        }
        return $rounded;
    }
}

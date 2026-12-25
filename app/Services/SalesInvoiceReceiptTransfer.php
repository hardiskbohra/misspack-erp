<?php

namespace App\Services;

use App\Models\CashflowAllocation;
use App\Models\CashflowEntry;
use App\Models\SalesInvoice;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Return one converted document's receipts to its source PI without a bank movement. */
class SalesInvoiceReceiptTransfer
{
    public function toSource(SalesInvoice $child, SalesInvoice $pi): array
    {
        $sameCurrency = strtoupper($child->currency ?: 'INR') === strtoupper($pi->currency ?: 'INR');
        $rate = (float) $child->conversion_source_rate;
        if ($rate <= 0 && $sameCurrency) $rate = 1.0; // legacy same-currency conversion
        if (! is_finite($rate) || $rate <= 0) {
            throw ValidationException::withMessages(['invoice' => 'The conversion exchange rate is missing. Ask Accounts to reconcile the source and receipts before deletion.']);
        }
        $sameUnits = $sameCurrency && abs($rate - 1.0) < 0.0000000005;
        $allocations = Schema::hasTable('cashflow_allocations')
            ? CashflowAllocation::where('sales_invoice_id', $child->id)->orderBy('id')->lockForUpdate()->get() : collect();
        $directIds = Schema::hasTable('cashflow_entries') && Schema::hasColumn('cashflow_entries', 'sales_invoice_id')
            ? CashflowEntry::where('sales_invoice_id', $child->id)->pluck('id') : collect();
        $ids = $directIds->merge($allocations->pluck('cashflow_entry_id'))->unique()->sort()->values();
        $entries = $ids->isNotEmpty() ? CashflowEntry::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id') : collect();
        if ($entries->count() !== $ids->count()) {
            throw ValidationException::withMessages(['invoice' => 'A linked cashflow changed. Reload and ask Accounts to reconcile it.']);
        }
        $snapshot = ['opening_credit' => (float) $child->amount_paid, 'source_rate' => $rate,
            'entries' => $entries->map(fn ($row) => $row->getAttributes())->all(),
            'allocations' => $allocations->map(fn ($row) => $row->getAttributes())->all()];
        foreach ($allocations as $allocation) {
            if ($entries->get($allocation->cashflow_entry_id)->isOperationalExpenseMirror()) {
                if (! $allocation->delete()) throw ValidationException::withMessages(['invoice' => 'The expense link could not be removed. Nothing was changed.']);
                continue;
            }
            if (! $sameUnits) {
                if (strtoupper((string) ($allocation->document_currency ?: $child->currency)) !== strtoupper($child->currency)) {
                    throw ValidationException::withMessages(['invoice' => 'A converted receipt uses an unexpected document currency. Ask Accounts to reconcile it.']);
                }
                $allocation->document_amount = $this->toSourceAmount($allocation->documentAmount(), $rate);
                $allocation->document_currency = $pi->currency;
            }
            $allocation->sales_invoice_id = $pi->id;
            $allocation->project_id = $pi->project_id;
            if (! $allocation->save()) throw ValidationException::withMessages(['invoice' => 'The receipt transfer could not be saved. Nothing was changed.']);
        }
        foreach ($entries as $entry) {
            if ((int) $entry->sales_invoice_id !== (int) $child->id) continue;
            if ($entry->isOperationalExpenseMirror()) {
                $entry->sales_invoice_id = null;
                if (! $entry->save()) throw ValidationException::withMessages(['invoice' => 'The expense link could not be removed. Nothing was changed.']);
                continue;
            }
            if ($entry->allocations()->exists()) {
                throw ValidationException::withMessages(['invoice' => 'A direct receipt also has allocations. Ask Accounts to reconcile it before deletion.']);
            }
            $entry->client_id = $pi->client_id;
            $entry->related_party_type = 'client';
            $entry->related_party_name = $pi->client_company_name;
            if ($sameUnits) {
                $entry->sales_invoice_id = $pi->id;
                $entry->project_id = $pi->project_id;
            } else {
                if (! Schema::hasTable('cashflow_allocations') || $entry->isMoneyOut()) {
                    throw ValidationException::withMessages(['invoice' => 'A foreign-currency direct refund must be reconciled before conversion reversal. Nothing was changed.']);
                }
                $amount = $entry->amountMoved();
                $entry->sales_invoice_id = null;
                $entry->project_id = null;
                $entry->allocations()->create(['sales_invoice_id' => $pi->id, 'project_id' => $pi->project_id,
                    'amount' => $amount, 'document_amount' => $this->toSourceAmount($amount, $rate),
                    'currency' => $entry->currency ?: $child->currency, 'document_currency' => $pi->currency,
                    'note' => 'Returned to source PI on conversion reversal; bank amount retained.']);
            }
            if ($entry->invoice_bill_number === $child->invoice_number) $entry->invoice_bill_number = $pi->invoice_number;
            if (! $entry->save()) throw ValidationException::withMessages(['invoice' => 'The receipt transfer could not be saved. Nothing was changed.']);
        }
        $pi->amount_paid = round((float) $pi->amount_paid + $this->toSourceAmount((float) $child->amount_paid, $rate), 3);
        $pi->unsetRelation('payments')->unsetRelation('cashflowAllocations')->unsetRelation('adjustments');
        return $snapshot;
    }

    private function toSourceAmount(float $amount, float $rate): float
    {
        $value = round($amount / $rate, 3);
        if (! is_finite($value) || (abs($amount) >= 0.0005 && abs($value) < 0.001)) {
            throw ValidationException::withMessages(['invoice' => 'A receipt cannot be represented in the source currency at three decimals. Ask Accounts to reconcile it; nothing was changed.']);
        }
        return $value;
    }
}

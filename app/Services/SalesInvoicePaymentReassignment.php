<?php

namespace App\Services;

use App\Models\CashflowAllocation;
use App\Models\CashflowEntry;
use App\Models\SalesInvoice;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Reapply only this invoice's existing money; bank amounts never change. */
class SalesInvoicePaymentReassignment
{
    /** The caller holds the invoice lock and transaction; $data is the validated edit. */
    public function apply(SalesInvoice $invoice, array &$data, ?float $rate): void
    {
        $oldCurrency = strtoupper((string) ($invoice->currency ?: 'INR'));
        $newCurrency = strtoupper((string) ($data['currency'] ?? $oldCurrency));
        $oldClient = (int) $invoice->client_id;
        $newClient = (int) (array_key_exists('client_id', $data) ? $data['client_id'] : $invoice->client_id);
        $oldProject = (int) $invoice->project_id;
        $newProject = (int) (array_key_exists('project_id', $data) ? $data['project_id'] : $invoice->project_id);
        $currencyChanged = $oldCurrency !== $newCurrency;
        if ($newProject && $newClient && ($oldClient !== $newClient || $oldProject !== $newProject)
            && Schema::hasTable('projects')) {
            $projectClient = (int) \App\Models\Project::whereKey($newProject)->value('client_id');
            if ($projectClient && $projectClient !== $newClient) {
                throw ValidationException::withMessages(['project_id' => 'Choose a project belonging to the new client, or clear the project before reassigning this invoice and its receipts.']);
            }
        }
        if (! $currencyChanged && $oldClient === $newClient && $oldProject === $newProject) return;

        $allocations = Schema::hasTable('cashflow_allocations')
            ? CashflowAllocation::where('sales_invoice_id', $invoice->id)->orderBy('id')->lockForUpdate()->get() : collect();
        $directIds = Schema::hasTable('cashflow_entries') && Schema::hasColumn('cashflow_entries', 'sales_invoice_id')
            ? CashflowEntry::where('sales_invoice_id', $invoice->id)->pluck('id') : collect();
        $ids = $directIds->merge($allocations->pluck('cashflow_entry_id'))->unique()->sort()->values();
        $entries = $ids->isNotEmpty() ? CashflowEntry::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id') : collect();
        if ($entries->count() !== $ids->count()) {
            throw ValidationException::withMessages(['invoice' => 'A linked receipt changed. Reload and ask Accounts to reconcile it.']);
        }
        $expenseIds = $entries->filter(fn ($entry) => $entry->isOperationalExpenseMirror())->keys();
        $hasMoney = abs((float) $invoice->amount_paid) >= 0.0005 || $entries->except($expenseIds->all())->isNotEmpty();
        if ($currencyChanged && $hasMoney) {
            if (! $rate || ! is_finite($rate) || $rate <= 0) {
                throw ValidationException::withMessages(['payment_reassignment_rate' => 'Enter how many units of the new currency equal one unit of the old invoice currency to reassign its existing receipts.']);
            }
            if (abs((float) ($data['amount_paid'] ?? 0) - (float) $invoice->amount_paid) > 0.0005) {
                throw ValidationException::withMessages(['amount_paid' => 'Keep the old opening payment unchanged while changing currency. It will be converted using the reassignment rate; make any separate correction afterwards.']);
            }
            $data['amount_paid'] = $this->convert((float) $invoice->amount_paid, $rate);
        }
        foreach ($allocations as $allocation) {
            if ($expenseIds->contains($allocation->cashflow_entry_id)) {
                if (! $allocation->delete()) throw new \RuntimeException('Expense allocation unlink failed.');
                continue;
            }
            if ($currencyChanged) {
                $from = strtoupper((string) ($allocation->document_currency ?: $oldCurrency));
                if ($from !== $oldCurrency) {
                    throw ValidationException::withMessages(['invoice' => 'A receipt allocation has a different document currency. Ask Accounts to reconcile it before changing currency.']);
                }
                $allocation->document_amount = $this->convert($allocation->documentAmount(), (float) $rate);
                $allocation->document_currency = $newCurrency;
            }
            if ($oldProject !== $newProject) $allocation->project_id = $newProject ?: null;
            if (! $allocation->save()) throw new \RuntimeException('Payment reassignment failed.');
        }
        foreach ($entries as $entry) {
            if ((int) $entry->sales_invoice_id !== (int) $invoice->id) continue;
            if ($expenseIds->contains($entry->id)) {
                $entry->sales_invoice_id = null;
                if (! $entry->save()) throw new \RuntimeException('Expense unlink failed.');
                continue;
            }
            if ($entry->allocations()->exists()) {
                throw ValidationException::withMessages(['invoice' => 'A direct receipt also has allocations. Ask Accounts to reconcile it before changing ownership or currency.']);
            }
            if ($currencyChanged) {
                if (! Schema::hasTable('cashflow_allocations') || $entry->isMoneyOut()
                    || strtoupper((string) ($entry->currency ?: $oldCurrency)) !== $oldCurrency) {
                    throw ValidationException::withMessages(['invoice' => 'A direct refund or foreign-currency receipt must be reconciled in Cashflow before changing the invoice currency. No changes were saved.']);
                }
                $amount = $entry->amountMoved();
                if ($amount <= 0) throw ValidationException::withMessages(['invoice' => 'A linked receipt has no amount to reassign.']);
                $entry->sales_invoice_id = null;
                $entry->project_id = null;
                $entry->allocations()->create(['sales_invoice_id' => $invoice->id, 'project_id' => $newProject ?: null,
                    'amount' => $amount, 'document_amount' => $this->convert($amount, (float) $rate),
                    'currency' => $entry->currency ?: $oldCurrency, 'document_currency' => $newCurrency,
                    'note' => 'Invoice currency reassignment; original bank amount retained.']);
            } elseif ($oldProject !== $newProject) {
                $entry->project_id = $newProject ?: null;
            }
            if ($oldClient !== $newClient) {
                $entry->client_id = $newClient ?: null;
                $entry->related_party_type = 'client';
                $entry->related_party_name = $data['client_company_name'] ?? null;
            }
            if (! $entry->save()) throw new \RuntimeException('Payment reassignment failed.');
        }
    }

    private function convert(float $amount, float $rate): float
    {
        $converted = round($amount * $rate, 3);
        if (! is_finite($converted) || (abs($amount) >= 0.0005 && abs($converted) < 0.001)) {
            throw ValidationException::withMessages(['payment_reassignment_rate' => 'This rate would round an existing payment to zero or is too large. Choose a representable rate; nothing was changed.']);
        }
        return $converted;
    }
}

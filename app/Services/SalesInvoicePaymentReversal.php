<?php

namespace App\Services;

use App\Models\CashflowAccount;
use App\Models\CashflowAllocation;
use App\Models\CashflowEntry;
use App\Models\SalesInvoice;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Post labelled ERP offsets for the exact cashflow portions of a deleted invoice. */
class SalesInvoicePaymentReversal
{
    /** Caller owns the invoice lock and the transaction. No bank transfer is made. */
    public function reverse(SalesInvoice $invoice): array
    {
        if (! Schema::hasTable('cashflow_entries') || ! Schema::hasColumn('cashflow_entries', 'sales_invoice_id')) return [];
        $allocationRows = Schema::hasTable('cashflow_allocations')
            ? CashflowAllocation::where('sales_invoice_id', $invoice->id)->orderBy('id')->lockForUpdate()->get()
            : collect();
        $directIds = CashflowEntry::where('sales_invoice_id', $invoice->id)->pluck('id')->all();
        $ids = collect($directIds)->merge($allocationRows->pluck('cashflow_entry_id'))->unique()->sort()->values();
        if ($ids->isEmpty()) return [];
        if (! Schema::hasTable('invoice_payment_reversals')) {
            throw ValidationException::withMessages(['invoice' => 'The invoice payment reversal register is required. Run the pending database migrations.']);
        }

        $entries = CashflowEntry::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($entries->count() !== $ids->count()) {
            throw ValidationException::withMessages(['invoice' => 'A linked cashflow entry no longer exists. Reload and ask Accounts to reconcile it.']);
        }
        $accountIds = $entries->pluck('account_id')->filter()->unique()->sort()->values();
        $accounts = CashflowAccount::whereIn('id', $accountIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $result = [];
        foreach ($entries as $entry) {
            $own = $allocationRows->where('cashflow_entry_id', $entry->id);
            $direct = (int) $entry->sales_invoice_id === (int) $invoice->id;
            $allAllocations = Schema::hasTable('cashflow_allocations')
                ? $entry->allocations()->lockForUpdate()->get() : collect();
            if ($entry->isOperationalExpenseMirror()) {
                // A shipment/vendor cost is genuine expenditure, not a refund
                // to the customer. Detach only this document's association;
                // preserve the cost, project, bank amount and other slices.
                $before = $entry->getAttributes();
                if ($direct) {
                    $entry->sales_invoice_id = null;
                    if (! $entry->save()) throw new \RuntimeException('Expense unlink failed.');
                }
                foreach ($own as $allocation) {
                    if (! $allocation->delete()) throw new \RuntimeException('Expense allocation unlink failed.');
                }
                $result[] = ['operational_link_detached' => true, 'original_entry' => $before,
                    'allocations' => $own->map(fn ($row) => $row->getAttributes())->all()];
                continue;
            }
            // A legacy row that claims both a full direct application and slices
            // cannot be reversed without guessing which party owns the money.
            if (($direct && $allAllocations->isNotEmpty()) || $entry->isInvoiceReversal()
                || ! $entry->account_id || ! $accounts->has($entry->account_id)
                || ((float) $entry->credit_amount > 0 && (float) $entry->debit_amount > 0)) {
                throw ValidationException::withMessages(['invoice' => 'A linked cashflow contains conflicting applications. Ask Accounts to reconcile it before deletion; nothing was changed.']);
            }
            $amount = round($direct ? $entry->amountMoved() : (float) $own->sum('amount'), 3);
            $used = round((float) $allAllocations->sum('amount') + $entry->invoiceReversedAmount(), 3);
            if ($amount <= 0 || $used > $entry->amountMoved() + 0.0005) {
                throw ValidationException::withMessages(['invoice' => 'A linked cashflow amount no longer reconciles. Reload and ask Accounts to review it; nothing was changed.']);
            }
            $before = $entry->getAttributes();
            if ($direct) {
                // Preserve the client before detaching an old entry which had
                // derived its ownership only from the invoice relationship.
                $entry->sales_invoice_id = null;
                $entry->project_id = null;
                if (! $entry->client_id && $invoice->client_id) $entry->client_id = $invoice->client_id;
                if (! $entry->related_party_name) $entry->related_party_name = $invoice->client_company_name;
                if (! $entry->save()) throw new \RuntimeException('Cashflow unlink failed.');
            }
            foreach ($own as $allocation) {
                if (! $allocation->delete()) throw new \RuntimeException('Cashflow allocation unlink failed.');
            }

            $isOut = $entry->isMoneyOut();
            $reversal = CashflowEntry::create([
                'entry_date' => now()->toDateString(),
                'particular' => 'ERP invoice deletion reversal — '.$invoice->invoice_number,
                'transaction_type' => $isOut ? 'credit' : 'debit',
                'credit_amount' => $isOut ? $amount : 0,
                'debit_amount' => $isOut ? 0 : $amount,
                'currency' => $entry->currency ?: 'INR', 'account_id' => $entry->account_id,
                // Offset the party attached to the original bank row. Shared
                // allocations may span parties; never move the other slices.
                'client_id' => $entry->client_id,
                'related_party_type' => $entry->client_id ? 'client' : null,
                'related_party_name' => null,
                'accounting_status' => 'pending', 'created_by' => Auth::id(),
                'notes' => 'ERP accounting reversal for a deleted invoice; this is not a bank refund or an actual bank transfer. Reconcile externally.',
            ]);
            $linkId = DB::table('invoice_payment_reversals')->insertGetId([
                'original_entry_id' => $entry->id, 'reversal_entry_id' => $reversal->id,
                'amount' => $amount, 'invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number,
                'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $result[] = ['original_entry' => $before, 'allocations' => $own->map(fn ($row) => $row->getAttributes())->all(),
                'reversal_entry_id' => $reversal->id, 'reversal_link_id' => $linkId, 'amount' => $amount];
        }
        foreach ($accountIds as $accountId) CashflowLedger::recalculateAccount((int) $accountId);
        return $result;
    }
}

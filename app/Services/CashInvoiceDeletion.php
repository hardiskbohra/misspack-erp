<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CashflowAllocation;
use App\Models\CashflowEntry;
use App\Models\ProjectWorkflow;
use App\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** A converted Cash Invoice is deleted by reversing its settlement, never by unlinking money. */
class CashInvoiceDeletion
{
    public const AUDIT_EVENT = 'sales-invoices.cash-conversion-deleted';

    public static function numberWasReversed(string $number): bool
    {
        return Schema::hasTable('audit_logs') && AuditLog::where('event', self::AUDIT_EVENT)
            ->where('context->invoice->invoice_number', $number)->exists();
    }

    public function delete(SalesInvoice $invoice): SalesInvoice
    {
        return DB::transaction(function () use ($invoice) {
            $expectedProjectId = (int) $invoice->project_id;
            app(ProjectProducts::class)->prepareSalesChange([$expectedProjectId]);
            $current = SalesInvoice::findOrFail($invoice->id);
            if ((int) $current->project_id !== $expectedProjectId) {
                throw ValidationException::withMessages(['invoice' => 'The invoice project changed. Reload before reversing.']);
            }
            if (! $current->isConvertedCash()) {
                throw ValidationException::withMessages(['invoice' => 'Only a converted Cash Invoice can use this reversal.']);
            }
            // Every conversion/deletion in a settlement family takes the PI lock first.
            $pi = SalesInvoice::whereKey($current->source_proforma_id)->lockForUpdate()->firstOrFail();
            $children = SalesInvoice::where('source_proforma_id', $pi->id)->orderBy('id')->lockForUpdate()->get();
            $cash = $children->firstWhere('id', $current->id);
            if (! $cash || ! $cash->isConvertedCash() || $pi->invoice_type !== 'proforma' || $pi->status === 'cancelled') {
                throw ValidationException::withMessages(['invoice' => 'The conversion changed or its original PI is unavailable. Reload before deleting.']);
            }
            app(SalesInvoiceAdjustment::class)->assertDeletable($cash);
            $cashChildren = $children->filter(fn ($child) => $child->isCash());
            $taxChild = $pi->converted_invoice_id
                ? SalesInvoice::whereKey($pi->converted_invoice_id)->lockForUpdate()->first() : null;
            if ($taxChild && ! $taxChild->isCash() && ! Schema::hasColumn('sales_invoices', 'tax_converted_total_amount')) {
                throw ValidationException::withMessages(['invoice' => 'Run the pending tax invoice conversion reservation migration before reopening this PI. Nothing was changed.']);
            }
            if (! Schema::hasTable('audit_logs')) {
                throw ValidationException::withMessages(['invoice' => 'The audit register must be installed before reversing a Cash Invoice. Run the pending database migrations.']);
            }
            $base = round((float) $cashChildren->sum('conversion_base_amount'), 3);
            $gross = round((float) $cashChildren->sum('conversion_total_amount'), 3);
            if (abs($base - (float) $pi->cash_converted_base_amount) > 0.0005
                || abs($gross - (float) $pi->cash_converted_total_amount) > 0.0005
                || $base + (float) $pi->tax_converted_base_amount > $pi->cashConvertibleTotal() + 0.0005
                || $gross + (float) $pi->tax_converted_total_amount > (float) $pi->total_amount + 0.0005
                || $cashChildren->contains(fn ($child) => (float) $child->conversion_base_amount <= 0 || (float) $child->conversion_total_amount < 0)
                || ($pi->converted_invoice_id && ! $taxChild)) {
                throw ValidationException::withMessages(['invoice' => 'Conversion totals or ownership do not reconcile with the original PI. Ask Accounts to check the conversion before deleting. Nothing was changed.']);
            }

            $allocations = CashflowAllocation::where('sales_invoice_id', $cash->id)->orderBy('id')->lockForUpdate()->get();
            $entries = CashflowEntry::where('sales_invoice_id', $cash->id)->orderBy('id')->lockForUpdate()->get();
            $workflows = Schema::hasTable('project_workflows')
                ? ProjectWorkflow::where('commercial_sales_invoice_id', $cash->id)->orderBy('id')->lockForUpdate()->get() : new Collection;
            if ($workflows->contains(fn ($workflow) => $workflow->project_id != $pi->project_id)) {
                throw ValidationException::withMessages(['invoice' => 'This Cash Invoice is a baseline for another project. Correct that project link before deleting.']);
            }
            $snapshot = array_merge(app(SalesInvoiceChangeAudit::class)->snapshot($cash), [
                'pi_id' => $pi->id, 'pi_number' => $pi->invoice_number,
                'restored_base_amount' => (float) $cash->conversion_base_amount,
                'restored_gross_amount' => (float) $cash->conversion_total_amount,
                'returned_opening_credit' => (float) $cash->amount_paid,
                'returned_received_amount' => $cash->receivedAmount(),
                'receipt_entries' => $entries->map(fn ($entry) => $entry->only(['id', 'account_id', 'currency', 'credit_amount', 'debit_amount', 'invoice_bill_number']))->all(),
                'allocations' => $allocations->map(fn ($allocation) => $allocation->only(['id', 'cashflow_entry_id', 'amount', 'document_amount', 'currency', 'document_currency']))->all(),
                'pi_before' => $pi->only(['converted_invoice_id', 'cash_converted_base_amount', 'cash_converted_total_amount', 'amount_paid', 'balance_amount']),
                'restored_workflow_ids' => $workflows->modelKeys(),
            ]);

            // Move the exact receipt applications, not the bank rows; any
            // explicit currency reassignment is reversed into source units.
            $snapshot['receipt_transfer'] = app(SalesInvoiceReceiptTransfer::class)->toSource($cash, $pi);
            $remaining = $cashChildren->reject(fn ($child) => $child->id === $cash->id);
            $pi->cash_converted_base_amount = round((float) $remaining->sum('conversion_base_amount'), 3);
            $pi->cash_converted_total_amount = round((float) $remaining->sum('conversion_total_amount'), 3);
            // A surviving tax remainder still owns its separate reservation.
            if (! $taxChild || $taxChild->isCash()) $pi->converted_invoice_id = null;
            $pi->balance_amount = $pi->balanceDue();
            $this->requireSaved($pi->save());
            foreach ($workflows as $workflow) {
                $this->requireSaved($workflow->update(['commercial_sales_invoice_id' => $pi->id]));
            }
            $snapshot['dependent_links'] = app(SalesInvoiceDependentLinks::class)->detach($cash, $pi);

            $snapshot['pi_after'] = $pi->only(['converted_invoice_id', 'cash_converted_base_amount', 'cash_converted_total_amount', 'amount_paid', 'balance_amount']);
            $user = Auth::user();
            app(AuditTrail::class)->event(self::AUDIT_EVENT, [
                'actor_type' => 'office_user', 'actor_id' => $user?->id,
                'actor_name' => $user?->name, 'actor_identifier' => $user?->email,
                'auditable_type' => SalesInvoice::class, 'auditable_id' => $cash->id,
                'route_name' => 'sales-invoices.destroy', 'method' => 'DELETE', 'context' => $snapshot,
            ]);
            $this->requireSaved(AuditLog::where('event', self::AUDIT_EVENT)
                ->where('auditable_type', SalesInvoice::class)->where('auditable_id', $cash->id)
                ->where('context->invoice->invoice_number', $cash->invoice_number)->exists());
            // Retain attachment files for audit evidence; their metadata is above.
            // Foreign keys remove the deleted document's item/attachment/reminder rows.
            if (! $cash->delete()) {
                throw ValidationException::withMessages(['invoice' => 'The Cash Invoice could not be deleted. No reversal was saved.']);
            }
            if ($workflow = $pi->project?->workflow) {
                $workflows->push($workflow);
            }
            foreach ($workflows->unique('id') as $workflow) {
                app(ProjectWorkflowGates::class)->evaluateAll($workflow, Auth::id());
            }
            app(ProjectProducts::class)->refreshWorkflow((int) $pi->project_id);

            return $pi;
        });
    }

    private function requireSaved(bool $saved): void
    {
        if (! $saved) {
            throw ValidationException::withMessages(['invoice' => 'The financial reversal could not be saved. Nothing was changed.']);
        }
    }
}

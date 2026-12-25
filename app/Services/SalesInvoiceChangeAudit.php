<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CashflowAllocation;
use App\Models\CashflowEntry;
use App\Models\SalesInvoice;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Retain factual snapshots independently of a permanently deleted invoice. */
class SalesInvoiceChangeAudit
{
    public function snapshot(SalesInvoice $invoice): array
    {
        $rows = static fn ($query) => $query->get()->map(fn ($row) => $row->getAttributes())->all();
        return [
            'invoice' => Arr::except($invoice->getAttributes(), ['public_token', 'seller_account_number']),
            'items' => $rows($invoice->items()),
            'packaging_items' => Schema::hasTable('packaging_list_items') && Schema::hasColumn('packaging_list_items', 'source_item_id')
                ? DB::table('packaging_list_items')->where('source_type', 'sales_invoice')
                    ->whereIn('source_item_id', $invoice->items()->pluck('id'))->orderBy('id')->get()->map(fn ($row) => (array) $row)->all() : [],
            'attachments' => $rows($invoice->attachments()),
            'notes' => Schema::hasTable('sales_invoice_notes') ? $rows($invoice->adjustments()) : [],
            'sends' => Schema::hasTable('sales_invoice_sends') ? $rows($invoice->sends()) : [],
            'reminders' => Schema::hasTable('sales_invoice_reminders') ? $rows($invoice->reminders()) : [],
            // Capture every legacy link, including operational expenses that
            // customer-facing receipt relations intentionally exclude.
            'payments' => Schema::hasTable('cashflow_entries') && Schema::hasColumn('cashflow_entries', 'sales_invoice_id')
                ? $rows(CashflowEntry::where('sales_invoice_id', $invoice->id)->orderBy('entry_date')) : [],
            'allocations' => Schema::hasTable('cashflow_allocations')
                ? $rows(CashflowAllocation::where('sales_invoice_id', $invoice->id)->orderBy('id')) : [],
            'e_invoice' => Schema::hasTable('sales_invoice_e_invoices') ? $invoice->eInvoice()->first()?->getAttributes() : null,
        ];
    }

    public function record(string $event, SalesInvoice $invoice, array $context): void
    {
        if (! Schema::hasTable('audit_logs')) {
            throw ValidationException::withMessages(['invoice' => 'The audit register is required for changes to a sent invoice. Run the pending migrations.']);
        }
        $user = Auth::user();
        $record = AuditLog::create([
            'event' => $event, 'outcome' => 'success',
            'actor_type' => 'office_user', 'actor_id' => $user?->id,
            'actor_name' => $user?->name, 'actor_identifier' => $user?->email,
            'auditable_type' => SalesInvoice::class, 'auditable_id' => $invoice->id,
            'route_name' => request()->route()?->getName(), 'method' => request()->method(),
            'context' => $context, 'occurred_at' => now(),
        ]);
        if (! $record->exists) {
            throw ValidationException::withMessages(['invoice' => 'The invoice audit record could not be saved. Nothing was changed.']);
        }
    }
}

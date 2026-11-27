<?php

namespace App\Services;

use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use Illuminate\Validation\ValidationException;

/** Serialize new operational source links with invoice/line edits and deletion. */
class SalesInvoiceLinkGuard
{
    /** Caller owns the transaction; IDs are locked in stable order. */
    public function lockInvoices(array $ids, string $field = 'sales_invoice_id'): void
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values();
        if ($ids->isEmpty()) return;
        $found = SalesInvoice::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        if ($found->count() !== $ids->count()) {
            throw ValidationException::withMessages([$field => 'The selected sales invoice no longer exists. Reload and choose an available source.']);
        }
    }

    /** @param array<string, mixed> $data validated packing data including cartons */
    public function lockPackingSources(array $data): void
    {
        $invoiceIds = [$data['sales_invoice_id'] ?? null];
        if (($data['source_type'] ?? null) === 'sales_invoice') $invoiceIds[] = $data['source_id'] ?? null;
        $itemIds = collect($data['cartons'] ?? [])->flatMap(fn ($carton) => $carton['items'] ?? [])
            ->filter(fn ($item) => ($item['source_type'] ?? null) === 'sales_invoice' && ! empty($item['source_item_id']))
            ->pluck('source_item_id')->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values();

        // Discover parents without locking children first. The current locking
        // reads below recheck both parent and items after any deletion commits.
        $parents = $itemIds->isEmpty() ? collect() : SalesInvoiceItem::whereIn('id', $itemIds)->pluck('sales_invoice_id');
        if ($parents->count() !== $itemIds->count()) {
            throw ValidationException::withMessages(['source_id' => 'A sales-invoice packing source was removed. Reload the packing form.']);
        }
        $this->lockInvoices(array_merge($invoiceIds, $parents->all()), 'source_id');
        if ($itemIds->isNotEmpty()) {
            $current = SalesInvoiceItem::whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get(['id']);
            if ($current->count() !== $itemIds->count()) {
                throw ValidationException::withMessages(['source_id' => 'A sales-invoice packing line changed. Reload the packing form.']);
            }
        }
    }
}

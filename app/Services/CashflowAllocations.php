<?php

namespace App\Services;

use App\Models\CashflowEntry;
use App\Models\Project;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\VendorPaymentEntry;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Validate and persist the monetary slices behind one ledger entry. */
class CashflowAllocations
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public function prepare(CashflowEntry $entry, array $rows): array
    {
        if (! Schema::hasTable('cashflow_allocations')) {
            return [];
        }
        if ($entry->isInvoiceReversal()) {
            throw ValidationException::withMessages(['allocations' => 'An invoice deletion reversal cannot be allocated as a new payment.']);
        }

        $rows = array_values(array_filter($rows, fn ($row) => is_array($row) && (
            filled($row['amount'] ?? null)
            || filled($row['project_id'] ?? null)
            || filled($row['sales_invoice_id'] ?? null)
            || filled($row['purchase_invoice_id'] ?? null)
        )));

        $projects = Project::query()->whereIn('id', array_filter(array_column($rows, 'project_id')))->get()->keyBy('id');
        // Allocation links have no database FK. A current locking read must
        // serialize creation with invoice deletion; a repeatable-read snapshot
        // alone can otherwise resurrect a dangling link after deletion commits.
        $sales = SalesInvoice::query()->whereIn('id', array_filter(array_column($rows, 'sales_invoice_id')))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $purchases = PurchaseInvoice::query()->whereIn('id', array_filter(array_column($rows, 'purchase_invoice_id')))->get()->keyBy('id');
        $errors = [];
        $prepared = [];
        $total = 0.0;

        foreach ($rows as $index => $row) {
            $field = 'allocations.'.$index;
            $projectId = (int) ($row['project_id'] ?? 0) ?: null;
            $salesId = (int) ($row['sales_invoice_id'] ?? 0) ?: null;
            $purchaseId = (int) ($row['purchase_invoice_id'] ?? 0) ?: null;
            $amount = round((float) ($row['amount'] ?? 0), 3);

            if ($amount <= 0) {
                $errors[$field.'.amount'] = 'Enter an allocation amount greater than zero.';
            }
            if (! $projectId && ! $salesId && ! $purchaseId) {
                $errors[$field.'.project_id'] = 'Link this allocation to a project, sales invoice, purchase order or bill.';
            }
            if ($salesId && $purchaseId) {
                $errors[$field.'.sales_invoice_id'] = 'One allocation cannot point to both a sales and purchase document.';
            }
            if ($projectId && ! $projects->has($projectId)) {
                $errors[$field.'.project_id'] = 'The selected project no longer exists.';
            }

            $document = null;
            if ($salesId) {
                $document = $sales->get($salesId);
                if (! $document) {
                    $errors[$field.'.sales_invoice_id'] = 'The selected sales invoice no longer exists.';
                } elseif ($document->status === 'cancelled') {
                    $errors[$field.'.sales_invoice_id'] = 'A cancelled sales document cannot receive an allocation.';
                }
            } elseif ($purchaseId) {
                $document = $purchases->get($purchaseId);
                if (! $document) {
                    $errors[$field.'.purchase_invoice_id'] = 'The selected purchase document no longer exists.';
                } elseif (! $document->canReceiveMoney()) {
                    $errors[$field.'.purchase_invoice_id'] = $document->moneyGateMessage() ?: 'This purchase document cannot receive a payment allocation.';
                }
            }

            if ($document && $projectId && $document->project_id && (int) $document->project_id !== $projectId) {
                $errors[$field.'.project_id'] = 'The selected document belongs to a different project.';
            }
            if ($document && ! $projectId && $document->project_id) {
                $projectId = (int) $document->project_id;
            }

            $documentCurrency = $document ? strtoupper((string) ($document->currency ?: $entry->currency)) : null;
            $documentAmount = filled($row['document_amount'] ?? null)
                ? round((float) $row['document_amount'], 3)
                : null;

            if ($document) {
                if ($documentAmount === null && $documentCurrency !== strtoupper((string) $entry->currency)) {
                    $errors[$field.'.document_amount'] = 'Enter the amount applied in '.$documentCurrency.' for this foreign-currency document.';
                }
                $documentAmount ??= $amount;
                if ($documentAmount <= 0) {
                    $errors[$field.'.document_amount'] = 'The document amount must be greater than zero.';
                }
            } else {
                $documentAmount = null;
            }

            $total += $amount;
            $prepared[] = [
                'project_id' => $projectId,
                'sales_invoice_id' => $salesId,
                'purchase_invoice_id' => $purchaseId,
                'amount' => $amount,
                'document_amount' => $documentAmount,
                'currency' => strtoupper((string) ($entry->currency ?: 'INR')),
                'document_currency' => $documentCurrency,
                'note' => filled($row['note'] ?? null) ? trim((string) $row['note']) : null,
            ];
        }

        $available = round(max($entry->amountMoved() - $entry->invoiceReversedAmount(), 0), 3);
        if (round($total, 3) > $available) {
            $errors['allocations'] = 'Allocated amount '.number_format($total, 3)
                .' exceeds the remaining cashflow amount '.number_format($available, 3).' after invoice reversals.';
        }

        /* A vendor payment and its cashflow mirror are the same money. The
           vendor ledger already counts that payment against its bill, so a
           second bill allocation on the mirror would pay the invoice twice
           while only one bank entry exists. The message names the payment and
           the bill so the operator can see which record to correct. */
        if (array_filter(array_column($prepared, 'purchase_invoice_id'))
            && Schema::hasTable('vendor_payment_entries')
            && Schema::hasColumn('vendor_payment_entries', 'cashflow_entry_id')) {
            /* A row derived from this very cashflow entry is not a second
               record of the money — it is this row, seen from the vendor
               ledger — so a bill allocation here is the only place the bill is
               counted and stays allowed. */
            $mirrorPayment = VendorPaymentEntry::query()
                ->with('vendor')
                ->where('cashflow_entry_id', $entry->id)
                ->when(Schema::hasColumn('vendor_payment_entries', 'source'), fn ($query) => $query->where(function ($query) {
                    $query->whereNull('source')->orWhere('source', '!=', CashflowVendorPaymentSync::SOURCE);
                }))
                ->first();

            if ($mirrorPayment) {
                $vendorName = $mirrorPayment->vendor?->vendor_name;
                $bill = $mirrorPayment->purchase_invoice_id && Schema::hasTable('purchase_invoices')
                    ? PurchaseInvoice::query()->whereKey($mirrorPayment->purchase_invoice_id)->value('invoice_number')
                    : null;
                $errors['allocations'] = 'This cashflow row is only the bank mirror of vendor payment #'.$mirrorPayment->id
                    .($vendorName ? ' ('.$vendorName.')' : '')
                    .'. That payment is already the record that settles the bill'
                    .($bill ? ' ('.$bill.')' : '')
                    .' in the vendor ledger, so adding a purchase document here would count the same money twice. '
                    .'Keep this row on a project allocation, or change the bill on the vendor payment in Vendors → Payments.';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $prepared;
    }

    /** @param array<int, array<string, mixed>> $rows */
    public function sync(CashflowEntry $entry, array $rows): void
    {
        if (! Schema::hasTable('cashflow_allocations')) {
            return;
        }

        // A converted allocation is evidence for a linked bill. Rebuilding the
        // cashflow's rows would silently destroy that split, so serialize with
        // conversion and require reversal before editing or deleting it.
        $entry = CashflowEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
        if (Schema::hasColumn('purchase_invoices', 'conversion_kind')
            && $entry->allocations()->whereHas('purchaseInvoice', fn ($query) => $query->whereNotNull('conversion_kind'))->exists()) {
            throw ValidationException::withMessages(['allocations' => 'This cashflow is allocated to a linked purchase conversion. Reverse the conversion before changing its allocations.']);
        }

        // Serialize new and existing purchase links with reversal/deletion.
        // The allocation table has no foreign key to a purchase document.
        $purchaseIds = array_merge(
            $entry->allocations()->whereNotNull('purchase_invoice_id')->pluck('purchase_invoice_id')->all(),
            array_filter(array_column($rows, 'purchase_invoice_id'))
        );
        if ($purchaseIds) {
            PurchaseInvoice::whereIn('id', array_unique($purchaseIds))->orderBy('id')->lockForUpdate()->get();
        }
        $prepared = $this->prepare($entry, $rows);
        $oldSales = $entry->allocations()->whereNotNull('sales_invoice_id')->pluck('sales_invoice_id')->all();
        if ($entry->sales_invoice_id) $oldSales[] = (int) $entry->sales_invoice_id;
        $oldPurchases = $entry->allocations()->whereNotNull('purchase_invoice_id')->pluck('purchase_invoice_id')->all();
        $entry->allocations()->delete();

        if ($prepared) {
            $entry->allocations()->createMany($prepared);
        }
        /* The full cashflow form owns these links now. Legacy rows are rendered
           as an allocation before an edit; removing that row must really unlink
           it rather than silently preserving the old columns. Other module
           writers that still use the single links do not call this service. */
        if ($entry->project_id || $entry->sales_invoice_id) {
            $entry->forceFill(['project_id' => null, 'sales_invoice_id' => null])->saveQuietly();
        }

        $newSales = array_filter(array_column($prepared, 'sales_invoice_id'));
        $newPurchases = array_filter(array_column($prepared, 'purchase_invoice_id'));
        $this->refreshDocuments(array_unique(array_merge($oldSales, $newSales)), array_unique(array_merge($oldPurchases, $newPurchases)));
    }

    /** Keep stored balances/statuses aligned with allocation changes. */
    private function refreshDocuments(array $salesIds, array $purchaseIds): void
    {
        SalesInvoice::query()->whereIn('id', $salesIds)->get()->each(function (SalesInvoice $invoice) {
            $invoice->forceFill(['balance_amount' => $invoice->balanceDue()])->saveQuietly();
        });

        app(PurchaseInvoiceMoney::class)->refresh($purchaseIds);
    }
}

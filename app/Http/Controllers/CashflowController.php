<?php

namespace App\Http\Controllers;

use App\Helpers\DateRanges;
use App\Models\CashflowAccount;
use App\Models\CashflowCategory;
use App\Models\CashflowAttachment;
use App\Models\CashflowAllocation;
use App\Models\CashflowEntry;
use App\Models\CashflowMasterOption;
use App\Models\Project;
use App\Models\SavedView;
use App\Models\User;
use App\Services\CashflowAllocations;
use App\Services\CashflowAnalysis;
use App\Services\CashflowDateGroups;
use App\Services\CashflowFilters;
use App\Services\CashflowPickers;
use App\Services\CashflowLedger;
use App\Services\CashflowVendorPaymentSync;
use App\Services\SavedViews;
use App\Services\VendorPaymentCashflowSync;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CashflowController extends Controller
{
    /**
     * The lists every cashflow form is filled from live in one service
     * (`CashflowPickers`), shared with the recurring-rules screens: the rule
     * form and the entry form must offer the same accounts and the same people,
     * or a payment lands somewhere the other one cannot see.
     */
    public function __construct(private CashflowPickers $pickers)
    {
    }

    private const BULK_ACTIONS = [
        'mark_booked' => 'Mark booked',
        'mark_pending' => 'Mark pending',
        'mark_reconciled' => 'Mark reconciled',
        'mark_disputed' => 'Mark disputed',
        'delete' => 'Delete selected',
    ];

    public function index(Request $request): View
    {
        // Jumping back into a saved view simply re-runs its filters.
        if ($savedQuery = $this->resolveSavedView($request)) {
            return redirect()->route('cashflows.index', $savedQuery);
        }

        $filters = $this->filters($request);
        $today = DateRanges::today();

        /* A report opens its rows in the order it read them — oldest first — so
           a drill-down lands on the same rows the figure was summed over. Every
           other way into the ledger keeps its own newest-first order. */
        $oldestFirst = $request->query('sort') === 'oldest';

        $entries = $this->baseEntryQuery($filters)
            ->when($oldestFirst, fn ($query) => $query->oldest('entry_date')->oldest('id'), fn ($query) => $query->latest('entry_date')->latest('id'))
            ->paginate(100)
            ->withQueryString();

        $summaryQuery = $this->baseEntryQuery($filters, false);
        $stats = [
            'credit' => (clone $summaryQuery)->sum('credit_amount'),
            'debit' => (clone $summaryQuery)->sum('debit_amount'),
            'balance' => CashflowAccount::sum('current_balance'),
            'pending' => CashflowEntry::where('accounting_status', 'pending')->count(),
            'current_balance' => CashflowAccount::where('account_type', 'current')->sum('current_balance'),
            'saving_balance' => CashflowAccount::where('account_type', 'saving')->sum('current_balance'),
            'cash_balance' => CashflowAccount::where('account_type', 'cash')->sum('current_balance'),
        ];
        $stats['net'] = $stats['credit'] - $stats['debit'];

        // Which rows on this page are mirrors of a vendor payment / shipment
        // cost (one query each, never one per row).
        $mirroredPayments = app(VendorPaymentCashflowSync::class)->linkedMapFor($entries->pluck('id'));
        $mirroredShipmentCosts = app(\App\Services\ShipmentCostCashflowSync::class)->linkedShipmentMapFor($entries->pluck('id'));

        // The totals row: what the rows on this page add up to, next to the
        // same figures for the whole filtered set.
        $pageTotals = [
            'credit' => round((float) $entries->sum('credit_amount'), 3),
            'debit' => round((float) $entries->sum('debit_amount'), 3),
        ];
        $pageTotals['net'] = round($pageTotals['credit'] - $pageTotals['debit'], 3);
        $stats['net'] = round((float) $stats['credit'] - (float) $stats['debit'], 3);

        $shared = $this->sharedData();

        return view('cashflows.index', array_merge($shared, [
            'entries' => $entries,
            'stats' => $stats,
            'pageTotals' => $pageTotals,
            'chipCounts' => $this->chipCounts($filters, $today),
            /* The applied strip is drawn from the same list of dimensions that
               filtered the query, so a filter that arrives by link — a report
               cell, a saved view — is always visible and always removable. */
            'appliedFilters' => app(CashflowFilters::class)->applied($filters),
            'appliedFilterLabels' => app(CashflowFilters::class)->labels($filters),
            'dateRanges' => DateRanges::presets($today),
            'dateRangeLabels' => DateRanges::LABELS,
            'dateGroups' => new CashflowDateGroups($today),
            'activeRange' => DateRanges::keyOf($filters['dateFrom'] ?? null, $filters['dateTo'] ?? null, $today),
            'savedViews' => app(SavedViews::class)->forUser(Auth::id(), 'cashflows'),
            'mirroredPayments' => $mirroredPayments,
            'mirroredShipmentCosts' => $mirroredShipmentCosts,
            /* Which party field the quick dialog opens on. Page state, so the
               controller builds it: the view used to compute it in a `@php`
               block a hundred lines above its first use, and the page 500'd with
               `Undefined variable $quickPartyType` when that block was not in
               the copy being served (a stale compiled view is enough). */
            'bulkActions' => self::BULK_ACTIONS,
            'quickPartyType' => CashflowEntry::partyTypeFor(
                old('related_party_type'),
                $shared['relatedPartyOptions'] ?? []
            ),
            ...$filters,
        ]));
    }

    public function create(Request $request): View
    {
        $project = Project::query()->with('client')->find((int) $request->query('project_id'));
        $direction = in_array($request->query('transaction_type'), ['credit', 'debit'], true)
            ? $request->query('transaction_type')
            : 'debit';
        $entry = new CashflowEntry([
            'entry_date' => now()->toDateString(),
            'transaction_type' => $direction,
            'currency' => $project?->currency ?: 'INR',
            'accounting_status' => 'pending',
            'payment_mode' => 'neft',
            'related_party_type' => $project ? 'client' : 'other',
            'client_id' => $project?->client_id,
            'project_id' => $project?->id,
            'particular' => $project ? 'Project receipt · '.$project->project_number : null,
        ]);

        /* Opened from a vendor record: the payment is theirs, and the vendor
           ledger row follows it once it is saved. */
        $vendor = $request->query('vendor_id')
            ? \App\Models\Vendor::query()->find((int) $request->query('vendor_id'))
            : null;
        if ($vendor && ! $project) {
            $entry->vendor_id = $vendor->id;
            $entry->related_party_type = 'vendor';
            $entry->related_party_name = $vendor->vendor_name;
        }

        $fromId = (int) $request->query('from');
        if ($fromId > 0) {
            $source = CashflowEntry::query()->find($fromId);
            if ($source) {
                $entry->fill($source->only([
                    'particular', 'transaction_type', 'currency', 'account_id', 'category_id',
                    'payment_mode', 'client_id', 'vendor_id', 'employee_id', 'office_service_id',
                    'expense_head', 'related_party_type', 'related_party_name', 'project_id',
                    'sales_invoice_id', 'invoice_bill_number', 'notes',
                ]));
                $entry->credit_amount = $source->credit_amount;
                $entry->debit_amount = $source->debit_amount;
                $entry->accounting_status = 'pending';
                $entry->bank_reference_number = null;
                $entry->entry_date = now()->toDateString();
                if (Schema::hasTable('cashflow_allocations')) {
                    $source->load('allocations');
                    $entry->setRelation('allocations', $source->allocations);
                }
            }
        }

        return view('cashflows.form', array_merge($this->sharedData(), compact('entry')));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $allocationRows = $data['allocations'] ?? [];
        unset($data['allocations']);
        $data = CashflowEntry::alignPartyType($data);
        $data = $this->normalizeAmounts($data);
        $data['created_by'] = Auth::id();

        $entry = DB::transaction(function () use ($data, $allocationRows) {
            $entry = CashflowEntry::create($data);
            app(CashflowAllocations::class)->sync($entry, $allocationRows);
            /* Money paid to a linked vendor is a vendor-ledger payment too, or
               the vendor record and the statement never hear about it. */
            app(CashflowVendorPaymentSync::class)->sync($entry);
            $this->recalculateAccountLedger($entry->account_id);
            return $entry;
        });

        $returnTo = app(\App\Services\ProjectWorkflowReturn::class)->from($request);
        return $returnTo
            ? redirect()->to($returnTo)->with('success', 'Receipt saved. Workflow sources were recalculated.')
            : redirect()->route('cashflows.show', $entry)->with('success', 'Cashflow entry created successfully.');
    }

    public function quickStore(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'entry_date' => ['required', 'date'],
            'particular' => ['required', 'string'],
            'project_id' => ['nullable', 'integer'],
            'sales_invoice_id' => ['nullable', 'integer'],
            'invoice_bill_number' => ['nullable', 'string', 'max:255'],
            'bank_reference_number' => ['nullable', 'string', 'max:255'],
            'transaction_type' => ['required', 'in:credit,debit'],
            'amount' => ['required', 'numeric', 'decimal:0,3', 'min:0.001'],
            'currency' => ['nullable', Rule::in($this->masterKeys('currency', array_keys(CashflowEntry::currencyOptions())))],
            'account_id' => ['required', 'exists:cashflow_accounts,id'],
            'category_id' => ['nullable', 'exists:cashflow_categories,id'],
            'accounting_status' => ['nullable', Rule::in($this->masterKeys('accounting_status', array_keys(CashflowEntry::accountingStatusOptions())))],
            'payment_mode' => ['nullable', Rule::in($this->masterKeys('payment_mode', array_keys(CashflowEntry::paymentModeOptions())))],
            'related_party_type' => ['required', Rule::in($this->masterKeys('related_party_type', array_keys(CashflowEntry::relatedPartyOptions())))],
            /* A party is a linked client, a linked vendor, a linked employee, or
               a name typed in by hand. Quick Entry takes the link as well: the
               person being paid is exactly what a cash line often is. */
            'client_id' => ['nullable', 'integer'],
            'vendor_id' => ['nullable', 'integer'],
            'employee_id' => ['nullable', 'integer', 'exists:users,id'],
            'office_service_id' => ['nullable', 'integer', 'exists:office_services,id'],
            'expense_head' => ['nullable', 'string', 'max:255'],
            'related_party_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ]);

        $data['credit_amount'] = $data['transaction_type'] === 'credit' ? $data['amount'] : 0;
        $data['debit_amount'] = $data['transaction_type'] === 'debit' ? $data['amount'] : 0;
        unset($data['amount']);
        /* The link decides the label — a client picked in Quick Entry is a
           client entry, whatever the selector was left on. */
        $data = CashflowEntry::alignPartyType($data);
        $data['created_by'] = Auth::id();

        $entry = DB::transaction(function () use ($data) {
            if (! empty($data['sales_invoice_id'])) {
                // No FK protects this legacy direct link. Use a current locking
                // read so a concurrent invoice deletion cannot leave an orphan.
                $invoice = \App\Models\SalesInvoice::whereKey($data['sales_invoice_id'])->lockForUpdate()->first();
                if (! $invoice || $invoice->status === 'cancelled' || $invoice->isSuperseded()) {
                    throw ValidationException::withMessages(['sales_invoice_id' => 'The selected sales invoice is no longer available for a receipt. Reload and choose an active invoice.']);
                }
                if (strtoupper((string) ($data['currency'] ?? 'INR')) !== strtoupper((string) ($invoice->currency ?: 'INR'))) {
                    throw ValidationException::withMessages(['currency' => 'For a different invoice currency, use a cashflow allocation with an explicit document amount.']);
                }
                if ((! empty($data['client_id']) && (int) $data['client_id'] !== (int) $invoice->client_id)
                    || (! empty($data['project_id']) && (int) $invoice->project_id && (int) $data['project_id'] !== (int) $invoice->project_id)) {
                    throw ValidationException::withMessages(['sales_invoice_id' => 'The invoice client or project changed. Reload before recording this receipt.']);
                }
            }
            $entry = CashflowEntry::create($data);
            app(CashflowVendorPaymentSync::class)->sync($entry);
            $this->recalculateAccountLedger($entry->account_id);
            return $entry;
        });

        return redirect()->route('cashflows.show', $entry)->with('success', 'Quick cashflow entry created successfully.');
    }

    public function show(Request $request, CashflowEntry $cashflow): View
    {
        $with = ['account', 'category', 'creator', 'attachments.uploader', 'employee', 'project', 'salesInvoice'];
        if (Schema::hasTable('cashflow_allocations')) {
            $with[] = 'allocations.project';
            $with[] = 'allocations.salesInvoice';
            $with[] = 'allocations.purchaseInvoice';
        }
        if ($this->clientModelAvailable()) $with[] = 'client';
        if ($this->vendorModelAvailable()) $with[] = 'vendor';
        if (Schema::hasTable('office_services')) $with[] = 'officeService';
        /* And where the row came from, when the recurring module is installed:
           an entry that appeared overnight has to be able to say which rule
           wrote it. */
        if (Schema::hasTable('cashflow_recurrence_occurrences')) $with[] = 'recurrenceOccurrence.rule';
        $cashflow->load($with);

        $tabs = [
            'overview' => 'Overview',
            'documents' => 'Documents',
            'related' => 'Related',
        ];
        $tab = (string) $request->query('tab', 'overview');
        if (! array_key_exists($tab, $tabs)) {
            $tab = 'overview';
        }

        $related = $this->relatedEntries($cashflow);
        $missing = $this->recordGaps($cashflow);

        return view('cashflows.show', array_merge($this->sharedData(), [
            'entry' => $cashflow,
            'allocations' => $cashflow->relationLoaded('allocations') ? $cashflow->allocations : collect(),
            'tab' => $tab,
            'tabs' => $tabs,
            'tabCounts' => [
                'documents' => $cashflow->attachments->count(),
                'related' => $related->count(),
            ],
            'relatedEntries' => $related,
            'missing' => $missing,
            'previousEntry' => $this->neighbourEntry($cashflow, 'prev'),
            'nextEntry' => $this->neighbourEntry($cashflow, 'next'),
            'typeMonthTotal' => $this->typeMonthTotal($cashflow),
            'documentTypeOptions' => CashflowAttachment::documentTypeOptions(),
            'unlinkedDocuments' => CashflowAttachment::query()
                ->unlinked()
                ->orderByDesc('created_at')
                ->limit(50)
                ->get(),
            'linkedVendorPayment' => app(VendorPaymentCashflowSync::class)->linkedPaymentFor($cashflow),
            'derivedVendorPayment' => app(VendorPaymentCashflowSync::class)->derivedPaymentFor($cashflow),
            'linkedShipmentCost' => app(\App\Services\ShipmentCostCashflowSync::class)->linkedCostFor($cashflow),
        ]));
    }

    public function voucher(CashflowEntry $cashflow): View
    {
        $with = ['account', 'category', 'creator', 'client', 'vendor', 'employee'];
        if (Schema::hasTable('office_services')) {
            $with[] = 'officeService';
        }
        $cashflow->load($with);

        return view('cashflows.voucher', [
            'entry' => $cashflow,
            'paymentModeOptions' => $this->masterOptions('payment_mode', CashflowEntry::paymentModeOptions()),
        ]);
    }

    public function expenseStatement(CashflowEntry $cashflow): View
    {
        $cashflow->load(['account', 'category']);
        $from = now()->month >= 4
            ? now()->copy()->month(4)->day(1)->startOfDay()
            : now()->copy()->subYear()->month(4)->day(1)->startOfDay();
        $to = $from->copy()->addYear()->subDay()->endOfDay();

        $rows = CashflowEntry::query()
            ->with(['account', 'category'])
            ->where('transaction_type', 'debit')
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])
            ->when($cashflow->category_id, fn ($q) => $q->where('category_id', $cashflow->category_id))
            ->when(! $cashflow->category_id && $cashflow->expense_head, fn ($q) => $q->where('expense_head', $cashflow->expense_head))
            ->when(! $cashflow->category_id && ! $cashflow->expense_head, fn ($q) => $q->where('id', $cashflow->id))
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();

        return view('cashflows.expense-statement', [
            'entry' => $cashflow,
            'rows' => $rows,
            'from' => $from,
            'to' => $to,
            'head' => $cashflow->category?->name ?: ($cashflow->expense_head ?: 'Uncategorized'),
            'total' => (float) $rows->sum('debit_amount'),
        ]);
    }

    public function duplicate(CashflowEntry $cashflow): RedirectResponse
    {
        return redirect()->route('cashflows.create', ['from' => $cashflow->id]);
    }

    public function updateStatus(Request $request, CashflowEntry $cashflow): RedirectResponse
    {
        $data = $request->validate([
            'accounting_status' => ['required', Rule::in($this->masterKeys('accounting_status', array_keys(CashflowEntry::accountingStatusOptions())))],
        ]);
        $cashflow->update($data);

        return back()->with('success', 'Status set to '.$cashflow->statusLabel().'.');
    }

    public function storeAllocation(Request $request, CashflowEntry $cashflow): RedirectResponse
    {
        $rows = $cashflow->allocations()->get()->map(fn (CashflowAllocation $allocation) => $this->allocationRow($allocation))->all();
        /* Preserve an untouched legacy single link when the first detail-page
           allocation upgrades this entry to the multi-allocation structure. */
        if ($rows === [] && ($cashflow->project_id || $cashflow->sales_invoice_id)) {
            $rows[] = [
                'project_id' => $cashflow->project_id,
                'sales_invoice_id' => $cashflow->sales_invoice_id,
                'purchase_invoice_id' => null,
                'amount' => $cashflow->amountMoved(),
                'document_amount' => $cashflow->sales_invoice_id ? $cashflow->amountMoved() : null,
                'note' => null,
            ];
        }
        $rows[] = $this->validatedAllocation($request);

        DB::transaction(function () use ($cashflow, $rows) {
            app(CashflowAllocations::class)->sync($cashflow, $rows);
            /* A bill in the vendor's currency gives the ledger row its
               denomination; without one it stays a rupee row. */
            app(CashflowVendorPaymentSync::class)->sync($cashflow);
        });

        return back()->with('success', 'Allocation added successfully.');
    }

    public function updateAllocation(Request $request, CashflowEntry $cashflow, CashflowAllocation $allocation): RedirectResponse
    {
        $this->assertAllocationOwner($cashflow, $allocation);
        $replacement = $this->validatedAllocation($request);
        $rows = $cashflow->allocations()->get()->map(
            fn (CashflowAllocation $row) => $row->is($allocation) ? $replacement : $this->allocationRow($row)
        )->all();

        DB::transaction(function () use ($cashflow, $rows) {
            app(CashflowAllocations::class)->sync($cashflow, $rows);
            app(CashflowVendorPaymentSync::class)->sync($cashflow);
        });

        return back()->with('success', 'Allocation updated successfully.');
    }

    public function destroyAllocation(CashflowEntry $cashflow, CashflowAllocation $allocation): RedirectResponse
    {
        $this->assertAllocationOwner($cashflow, $allocation);
        $rows = $cashflow->allocations()->where('id', '!=', $allocation->id)->get()
            ->map(fn (CashflowAllocation $row) => $this->allocationRow($row))->all();

        DB::transaction(function () use ($cashflow, $rows) {
            app(CashflowAllocations::class)->sync($cashflow, $rows);
            /* The denomination came from the allocation; losing it puts the
               ledger row back in rupees. */
            app(CashflowVendorPaymentSync::class)->sync($cashflow);
        });

        return back()->with('success', 'Allocation deleted successfully.');
    }

    private function validatedAllocation(Request $request): array
    {
        return $request->validate([
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'sales_invoice_id' => ['nullable', 'integer', 'exists:sales_invoices,id'],
            'purchase_invoice_id' => ['nullable', 'integer', 'exists:purchase_invoices,id'],
            'amount' => ['required', 'numeric', 'decimal:0,3', 'min:0.001'],
            'document_amount' => ['nullable', 'numeric', 'decimal:0,3', 'min:0.001'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
    }

    private function allocationRow(CashflowAllocation $allocation): array
    {
        return $allocation->only([
            'project_id', 'sales_invoice_id', 'purchase_invoice_id',
            'amount', 'document_amount', 'note',
        ]);
    }

    private function assertAllocationOwner(CashflowEntry $cashflow, CashflowAllocation $allocation): void
    {
        abort_unless((int) $allocation->cashflow_entry_id === (int) $cashflow->id, 404);
    }

    public function edit(CashflowEntry $cashflow): View
    {
        if (Schema::hasTable('cashflow_allocations')) {
            $cashflow->load('allocations');
        }

        return view('cashflows.form', array_merge($this->sharedData(), [
            'entry' => $cashflow,
            'linkedVendorPayment' => app(VendorPaymentCashflowSync::class)->linkedPaymentFor($cashflow),
            'derivedVendorPayment' => app(VendorPaymentCashflowSync::class)->derivedPaymentFor($cashflow),
        ]));
    }

    public function update(Request $request, CashflowEntry $cashflow): RedirectResponse
    {
        $data = $this->validatedData($request);
        $allocationRows = $data['allocations'] ?? [];
        unset($data['allocations']);
        $data = CashflowEntry::alignPartyType($data);
        $data = $this->normalizeAmounts($data);
        $oldAccountId = $cashflow->account_id;

        DB::transaction(function () use ($cashflow, $data, $allocationRows, $oldAccountId) {
            if (Schema::hasTable('purchase_payment_splits')) {
                $payment = \App\Models\VendorPaymentEntry::where('cashflow_entry_id', $cashflow->id)->lockForUpdate()->first();
                if ($payment && $payment->protectedByPurchaseConversion()) {
                    throw ValidationException::withMessages(['entry' => 'This cashflow mirrors a payment linked to a partial purchase conversion. Reverse those conversions before changing it.']);
                }
            }
            $cashflow->update($data);
            app(CashflowAllocations::class)->sync($cashflow, $allocationRows);
            app(CashflowVendorPaymentSync::class)->sync($cashflow);
            $this->recalculateAccountLedger($oldAccountId);
            $this->recalculateAccountLedger($cashflow->account_id);
        });

        return redirect()->route('cashflows.show', $cashflow)->with('success', 'Cashflow entry updated successfully.');
    }

    public function destroy(CashflowEntry $cashflow): RedirectResponse
    {
        $result = DB::transaction(function () use ($cashflow) {
            $cashflow = CashflowEntry::query()->lockForUpdate()->findOrFail($cashflow->id);
            $reversed = app(VendorPaymentCashflowSync::class)->reverseForDeletion($cashflow);
            /* A ledger row that this entry created goes with it — removed while
               the link it is found by still exists. */
            app(CashflowVendorPaymentSync::class)->remove($cashflow);
            // Never leave a vendor payment or shipment cost pointing at a deleted entry.
            $detached = app(VendorPaymentCashflowSync::class)->detach($cashflow);
            $detached += app(\App\Services\ShipmentCostCashflowSync::class)->detach($cashflow);
            app(CashflowAllocations::class)->sync($cashflow, []);
            if (! $cashflow->delete()) throw ValidationException::withMessages(['entry' => 'The cashflow entry could not be deleted. No payment reversal was saved.']);
            $this->recalculateAccountLedger($cashflow->account_id);

            return ['reversed' => $reversed, 'detached' => $detached];
        });

        return redirect()->route('cashflows.index')->with(
            'success',
            'Cashflow entry deleted successfully.'
                .($result['reversed'] ? ' '.$result['reversed'].' linked '.\Illuminate\Support\Str::plural('vendor payment', $result['reversed']).' cancelled; linked purchase balances recalculated.' : '')
                .($result['detached'] ? ' Remaining vendor / shipment cost links were detached.' : '')
        );
    }

    /**
     * One action across the ledger rows ticked on the list: change accounting
     * status, or delete. Deletes reverse linked vendor payments, detach shipment mirrors and
     * rebuild the affected account ledgers, same as a single-row delete.
     */
    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(self::BULK_ACTIONS))],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
        ]);

        $entries = CashflowEntry::query()->whereIn('id', $data['ids'])->get();
        $done = 0;
        $reversed = 0;
        $statusMap = [
            'mark_pending' => 'pending',
            'mark_booked' => 'booked',
            'mark_reconciled' => 'reconciled',
            'mark_disputed' => 'disputed',
        ];

        DB::transaction(function () use ($data, $entries, $statusMap, &$done, &$reversed) {
            if (isset($statusMap[$data['action']])) {
                $status = $statusMap[$data['action']];
                foreach ($entries as $entry) {
                    $entry->update(['accounting_status' => $status]);
                    $done++;
                }

                return;
            }

            if ($data['action'] !== 'delete') {
                return;
            }

            $accountIds = [];
            foreach ($entries as $entry) {
                $entry = CashflowEntry::query()->lockForUpdate()->findOrFail($entry->id);
                $reversed += app(VendorPaymentCashflowSync::class)->reverseForDeletion($entry);
                app(CashflowVendorPaymentSync::class)->remove($entry);
                app(VendorPaymentCashflowSync::class)->detach($entry);
                app(\App\Services\ShipmentCostCashflowSync::class)->detach($entry);
                app(CashflowAllocations::class)->sync($entry, []);
                if ($entry->account_id) {
                    $accountIds[$entry->account_id] = true;
                }
                if (! $entry->delete()) throw ValidationException::withMessages(['entry' => 'A cashflow entry could not be deleted. No payment reversals were saved.']);
                $done++;
            }

            foreach (array_keys($accountIds) as $accountId) {
                $this->recalculateAccountLedger((int) $accountId);
            }
        });

        return back()->with(
            'success',
            $done.' '.\Illuminate\Support\Str::plural('entry', $done).' — '
                .mb_strtolower(self::BULK_ACTIONS[$data['action']]).' done.'
                .($reversed ? ' '.$reversed.' linked '.\Illuminate\Support\Str::plural('vendor payment', $reversed).' cancelled; linked purchase balances recalculated.' : '')
        );
    }

    public function storeAccount(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account_name' => ['required', 'string', 'max:255'],
            'account_type' => ['required', Rule::in($this->masterKeys('account_type', array_keys(CashflowAccount::typeOptions())))],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:255'],
            'ifsc_code' => ['nullable', 'string', 'max:30'],
            'branch' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', Rule::in($this->masterKeys('currency', array_keys(CashflowEntry::currencyOptions())))],
            'opening_balance' => ['nullable', 'numeric', 'decimal:0,3'],
            'notes' => ['nullable', 'string'],
        ]);

        $data['opening_balance'] = $data['opening_balance'] ?? 0;
        $data['current_balance'] = $data['opening_balance'];
        CashflowAccount::create($data);

        return back()->with('success', 'Cashflow account created successfully.');
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in($this->masterKeys('category_type', array_keys(CashflowCategory::typeOptions())))],
            'color' => ['nullable', 'string', 'max:20'],
        ]);

        CashflowCategory::firstOrCreate(['name' => $data['name'], 'type' => $data['type']], $data);

        return back()->with('success', 'Cashflow category created successfully.');
    }

    public function reports(Request $request): View
    {
        $reportData = $this->reportData($request);

        return view('cashflows.reports', array_merge($this->sharedData(), $reportData));
    }

    public function downloadPdf(Request $request)
    {
        $reportData = $this->reportData($request);
        $viewData = array_merge($this->sharedData(), $reportData, ['printMode' => true]);
        $fileName = 'cashflow-report-'.$reportData['from'].'-'.$reportData['to'].'.pdf';

        if (class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
            return \Barryvdh\DomPDF\Facade\Pdf::loadView('cashflows.pdf', $viewData)
                ->setPaper('a4', 'landscape')
                ->download($fileName);
        }

        return response()->view('cashflows.pdf', $viewData + [
            'pdfFallbackMessage' => 'Use the print dialog and choose Save as PDF to download this report.',
        ]);
    }

    private function validatedData(Request $request): array
    {
        return $request->validate([
            'entry_date' => ['required', 'date'],
            'particular' => ['required', 'string'],
            'project_id' => ['nullable', 'integer'],
            'sales_invoice_id' => ['nullable', 'integer'],
            'invoice_bill_number' => ['nullable', 'string', 'max:255'],
            'bank_reference_number' => ['nullable', 'string', 'max:255'],
            'transaction_type' => ['required', 'in:credit,debit'],
            'credit_amount' => ['nullable', 'numeric', 'min:0'],
            'debit_amount' => ['nullable', 'numeric', 'min:0'],
            'amount' => ['required', 'numeric', 'decimal:0,3', 'min:0.001'],
            'currency' => ['required', Rule::in($this->masterKeys('currency', array_keys(CashflowEntry::currencyOptions())))],
            'account_id' => ['required', 'exists:cashflow_accounts,id'],
            'category_id' => ['nullable', 'exists:cashflow_categories,id'],
            'accounting_status' => ['required', Rule::in($this->masterKeys('accounting_status', array_keys(CashflowEntry::accountingStatusOptions())))],
            'payment_mode' => ['nullable', Rule::in($this->masterKeys('payment_mode', array_keys(CashflowEntry::paymentModeOptions())))],
            /* A party is a linked client, a linked vendor, a linked employee, or
               a name typed in by hand: an entry needs one of them, and the row's
               label reads whichever is present. */
            'client_id' => ['nullable', 'integer'],
            'vendor_id' => ['nullable', 'integer'],
            'employee_id' => ['nullable', 'integer', 'exists:users,id'],
            'office_service_id' => ['nullable', 'integer', 'exists:office_services,id'],
            'expense_head' => ['nullable', 'string', 'max:255'],
            'related_party_type' => ['required', Rule::in($this->masterKeys('related_party_type', array_keys(CashflowEntry::relatedPartyOptions())))],
            'related_party_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'allocations' => ['nullable', 'array', 'max:100'],
            'allocations.*.project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'allocations.*.sales_invoice_id' => ['nullable', 'integer', 'exists:sales_invoices,id'],
            'allocations.*.purchase_invoice_id' => ['nullable', 'integer', 'exists:purchase_invoices,id'],
            'allocations.*.amount' => ['nullable', 'numeric', 'decimal:0,3', 'min:0.001'],
            'allocations.*.document_amount' => ['nullable', 'numeric', 'decimal:0,3', 'min:0.001'],
            'allocations.*.note' => ['nullable', 'string', 'max:500'],
        ]);
    }

    private function normalizeAmounts(array $data): array
    {
        $amount = (float) ($data['amount'] ?? 0);
    
        unset($data['amount']);
    
        if (($data['transaction_type'] ?? 'debit') === 'credit') {
            $data['credit_amount'] = $amount;
            $data['debit_amount'] = 0;
        } else {
            $data['debit_amount'] = $amount;
            $data['credit_amount'] = 0;
        }
    
        return $data;
    }

    /**
     * What each quick-view chip would show: the current filters plus that
     * chip's own dimension, so the number on a chip is the number of rows you
     * would actually get by clicking it.
     *
     * @return array<string, int>
     */
    private function chipCounts(array $filters, Carbon $today): array
    {
        $base = array_merge($filters, [
            'transactionType' => 'all',
            'accountingStatus' => 'all',
            'dateFrom' => null,
            'dateTo' => null,
            'documents' => 'all',
        ]);

        $count = function (array $overrides) use ($base) {
            return $this->baseEntryQuery(array_merge($base, $overrides), false)->count();
        };

        $counts = [
            'all' => $count([]),
            'credit' => $count(['transactionType' => 'credit']),
            'debit' => $count(['transactionType' => 'debit']),
            'pending' => $count(['accountingStatus' => 'pending']),
            // the month-end to-do list: entries with no bill on file
            'missing_documents' => $count(['documents' => 'missing']),
        ];

        /* The period chips. The ranges come from the shared helper, so the
           number on "Last month" is the number of rows that chip would show —
           in the same month the chip is labelled with. */
        foreach (DateRanges::presets($today) as $key => $range) {
            $counts[$key] = $count([
                'dateFrom' => $range['from'],
                'dateTo' => $range['to'],
            ]);
        }

        return $counts;
    }

    /**
     * When the request carries ?saved_view=ID, the saved query is what should
     * be rendered — this turns it back into the URL the list already speaks.
     *
     * @return array<string, string>
     */
    private function resolveSavedView(Request $request): array
    {
        $id = (int) $request->query('saved_view', 0);

        if (! $id) {
            return [];
        }

        $view = SavedView::query()
            ->where('module', 'cashflows')
            ->where(function ($query) {
                $query->where('user_id', Auth::id())->orWhere('is_shared', true);
            })
            ->find($id);

        return $view ? app(SavedViews::class)->queryFor($view) : [];
    }

    /**
     * The report as a spreadsheet.
     *
     * A CSV is data, so the numbers are raw (two or three decimals, no symbols and no
     * grouping) and the header says what was asked for — which dimension, which
     * bucket, which figure, against what. A file that leaves the app has to
     * explain itself a year later, and the columns are the periods on screen in
     * the same order, so the sheet and the page can be read against each other.
     */
    public function exportReport(Request $request)
    {
        $data = $this->reportData($request);
        $report = $data['report'];
        $fileName = 'cashflow-report-'.$report['from'].'-'.$report['to'].'.csv';

        return response()->streamDownload(function () use ($data, $report) {
            $out = fopen('php://output', 'w');

            /* Excel reads a UTF-8 CSV only when it starts with a byte-order
               mark; without it a currency sign in a group name arrives as
               mojibake. */
            fwrite($out, "\xEF\xBB\xBF");

            $row = function (array $cells) use ($out) {
                fputcsv($out, $cells);
            };

            $row(['Cashflow report']);
            $row(['Grouped by', $data['dimensions'][$report['dimension']]['label'] ?? $report['dimension']]);
            $row(['Period', $data['units'][$report['unit']] ?? $report['unit']]);
            $row(['Figure', $data['measures'][$report['measure']] ?? $report['measure']]);
            $row(['Compared with', $data['comparisons'][$report['comparison']] ?? $report['comparison']]);
            $row(['Range', $report['from'], $report['to']]);
            $row(['Currency', $report['currencies'] === [] ? '-' : implode(' / ', $report['currencies'])]);

            $header = ['Group', 'Value'];
            foreach ($report['periods'] as $period) {
                $header[] = $period['label'];

                if ($report['comparison'] !== 'none') {
                    $header[] = $period['label'].' ('.($period['compare_label'] ?: 'compared').')';
                }
            }
            $header[] = 'Money in';
            $header[] = 'Money out';
            $header[] = 'Net';
            $row($header);

            $money = fn ($value) => \App\Helpers\CommonHelper::decimal($value);

            foreach ($report['rows'] as $reportRow) {
                $cells = [$data['dimensions'][$report['dimension']]['label'] ?? '', $reportRow['label']];

                foreach ($report['periods'] as $index => $period) {
                    $cell = $reportRow['cells'][$index] ?? null;
                    $cells[] = $cell ? $money($cell['measure_value']) : '';

                    if ($report['comparison'] !== 'none') {
                        $cells[] = $cell ? $money($cell['compare_value']) : '';
                    }
                }

                $cells[] = $money($reportRow['credit']);
                $cells[] = $money($reportRow['debit']);
                $cells[] = $money($reportRow['net']);
                $row($cells);
            }

            $totals = ['Total', ''];
            foreach ($report['periods'] as $index => $period) {
                $cell = $report['totals']['cells'][$index] ?? null;
                $totals[] = $cell ? $money($cell['measure_value']) : '';

                if ($report['comparison'] !== 'none') {
                    $totals[] = $cell ? $money($cell['compare_value']) : '';
                }
            }
            $totals[] = $money($report['totals']['credit']);
            $totals[] = $money($report['totals']['debit']);
            $totals[] = $money($report['totals']['net']);
            $row($totals);

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function storeSavedView(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'is_shared' => ['nullable', 'boolean'],
            /* A view belongs to the screen that saved it: the ledger's views
               filter rows, the report's views describe a grouping, and mixing
               the two would apply one screen's vocabulary to the other. */
            'module' => ['nullable', Rule::in(['cashflows', self::REPORT_VIEW_MODULE])],
        ]);

        app(SavedViews::class)->save(
            Auth::id(),
            $data['module'] ?? 'cashflows',
            $data['name'],
            $request->query(),
            $request->boolean('is_shared')
        );

        return back()->with('success', 'View "'.$data['name'].'" saved.');
    }

    public function destroySavedView(SavedView $savedView): RedirectResponse
    {
        abort_unless((int) $savedView->user_id === (int) Auth::id(), 403);

        app(SavedViews::class)->delete((int) Auth::id(), (int) $savedView->id);

        return back()->with('success', 'Saved view removed.');
    }

    private function relatedEntries(CashflowEntry $entry)
    {
        $query = CashflowEntry::query()
            ->with(['account', 'category'])
            ->where('id', '!=', $entry->id)
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->limit(12);

        $matched = false;
        foreach (CashflowEntry::partyLinkColumns() as $column) {
            if (! Schema::hasColumn('cashflow_entries', $column)) {
                continue;
            }
            if (! empty($entry->{$column})) {
                $query->where($column, $entry->{$column});
                $matched = true;
                break;
            }
        }
        if (! $matched && $entry->category_id) {
            $query->where('category_id', $entry->category_id)
                ->whereMonth('entry_date', optional($entry->entry_date)->month ?? now()->month)
                ->whereYear('entry_date', optional($entry->entry_date)->year ?? now()->year);
            $matched = true;
        }
        if (! $matched) {
            return collect();
        }

        return $query->get();
    }

    private function recordGaps(CashflowEntry $entry): array
    {
        $gaps = [];
        if ($entry->attachments->isEmpty()) {
            $gaps[] = 'Supporting document';
        }
        if (($entry->accounting_status ?? '') === 'pending') {
            $gaps[] = 'Accounting status still pending';
        }
        if ($entry->partyLabel() === '') {
            $gaps[] = 'Related party';
        }
        if (! $entry->category_id && ! $entry->expense_head) {
            $gaps[] = 'Category or expense head';
        }

        return $gaps;
    }

    private function neighbourEntry(CashflowEntry $entry, string $direction): ?CashflowEntry
    {
        $query = CashflowEntry::query()->where('account_id', $entry->account_id);
        if ($direction === 'prev') {
            return $query->where(function ($q) use ($entry) {
                $q->where('entry_date', '<', $entry->entry_date)
                    ->orWhere(function ($inner) use ($entry) {
                        $inner->where('entry_date', $entry->entry_date)->where('id', '<', $entry->id);
                    });
            })->orderByDesc('entry_date')->orderByDesc('id')->first();
        }

        return $query->where(function ($q) use ($entry) {
            $q->where('entry_date', '>', $entry->entry_date)
                ->orWhere(function ($inner) use ($entry) {
                    $inner->where('entry_date', $entry->entry_date)->where('id', '>', $entry->id);
                });
        })->orderBy('entry_date')->orderBy('id')->first();
    }

    private function typeMonthTotal(CashflowEntry $entry): float
    {
        if (! $entry->entry_date) {
            return 0;
        }

        return (float) CashflowEntry::query()
            ->where('transaction_type', $entry->transaction_type)
            ->when($entry->category_id, fn ($q) => $q->where('category_id', $entry->category_id))
            ->when(! $entry->category_id && $entry->expense_head, fn ($q) => $q->where('expense_head', $entry->expense_head))
            ->whereYear('entry_date', $entry->entry_date->year)
            ->whereMonth('entry_date', $entry->entry_date->month)
            ->sum($entry->isMoneyOut() ? 'debit_amount' : 'credit_amount');
    }

    /**
     * The request's filters, in the one vocabulary the module speaks.
     *
     * The parsing lives in `CashflowFilters` because the analysis builder links
     * back into this list: a report cell opens the ledger filtered by the
     * dimension and the period it was built from, and a filter that meant one
     * thing on the report and another here would make the drill-down a lie.
     */
    private function filters(Request $request): array
    {
        return app(CashflowFilters::class)->fromRequest($request);
    }

    private function baseEntryQuery(array $filters, bool $withRelations = true)
    {
        $with = ['account', 'category'];
        if ($withRelations) {
            $with[] = 'creator';
            if ($this->clientModelAvailable()) $with[] = 'client';
            if ($this->vendorModelAvailable()) $with[] = 'vendor';
            if (Schema::hasTable('office_services')) $with[] = 'officeService';
            /* the employee the entry was filed against: one relation, loaded
               with the page rather than looked up per row */
            $with[] = 'employee';
        }

        $query = CashflowEntry::query()
            ->when($withRelations, fn ($q) => $q->with($with), fn ($q) => $q->with(['account', 'category']))
            /* The paperclip on a row is this count, fetched with the page
               instead of one query per row. Only the list asks for relations,
               so the reports and the chip counts never pay for it. */
            ->when($withRelations, fn ($q) => $q->withCount('attachments'))
            ->when($withRelations && Schema::hasTable('cashflow_allocations'), fn ($q) => $q
                ->withCount('allocations')
                ->withSum('allocations as allocated_amount', 'amount'));

        return app(CashflowFilters::class)->apply($query, $filters);
    }

    /**
     * The analysis builder's payload.
     *
     * Everything the report page draws — the matrix, the chips, the drill links,
     * the CSV — comes out of this one method, so a figure on the screen and the
     * rows behind it cannot be built from two different queries.
     */
    private function reportData(Request $request): array
    {
        $analysis = app(CashflowAnalysis::class);
        $filters = $this->filters($request);

        $dimension = $this->reportDimension($request);
        $unit = $this->reportUnit($request);
        $measure = $analysis->measure((string) $request->query('measure', 'net'));
        $comparison = $analysis->comparison((string) $request->query('comparison', 'none'));

        [$from, $to] = $this->reportWindow($request, $unit);

        /* The window is a filter like any other: the report's rows, its counts,
           its drill links and the ledger it opens all read these two dates, so a
           cell can never mean a different set of rows than it counted. */
        $filters['dateFrom'] = $from;
        $filters['dateTo'] = $to;

        $report = $analysis->build($filters, $dimension, $unit, $measure, $comparison, $from, $to);
        $report = $this->decorateReport($report, $filters);

        $query = $request->query();
        $query['dimension'] = $dimension;
        $query['period_unit'] = $unit;
        $query['measure'] = $measure;
        $query['comparison'] = $comparison;
        $query['date_from'] = $report['from'];
        $query['date_to'] = $report['to'];
        unset($query['page'], $query['saved_view'], $query['period'], $query['date'], $query['report_type']);

        return [
            ...$filters,
            'filterState' => $filters,
            'report' => $report,
            'reportQuery' => $query,
            'dimensions' => CashflowAnalysis::DIMENSIONS,
            'units' => CashflowAnalysis::UNITS,
            'measures' => CashflowAnalysis::MEASURES,
            'comparisons' => CashflowAnalysis::COMPARISONS,
            'dimension' => $dimension,
            'unit' => $unit,
            'measure' => $measure,
            'comparison' => $comparison,
            'dateFrom' => Carbon::parse($report['from']),
            'dateTo' => Carbon::parse($report['to']),
            'appliedFilters' => app(CashflowFilters::class)->applied($filters),
            'appliedFilterLabels' => app(CashflowFilters::class)->labels($filters),
            'dateRanges' => DateRanges::presets(),
            'dateRangeLabels' => DateRanges::LABELS,
            'activeRange' => DateRanges::keyOf($report['from'], $report['to']),
            'savedViews' => app(SavedViews::class)->forUser(Auth::id(), self::REPORT_VIEW_MODULE),
        ];
    }

    /** The module name saved report views are stored under. */
    public const REPORT_VIEW_MODULE = 'cashflow-reports';

    /**
     * Which column the rows are grouped by.
     *
     * The page used to offer four hard-coded report types; a link from that
     * version still names one of them, so the old words keep working while the
     * picker offers everything the module can group by.
     */
    private function reportDimension(Request $request): string
    {
        $dimension = (string) $request->query('dimension', '');

        if (array_key_exists($dimension, CashflowAnalysis::DIMENSIONS)) {
            return $dimension;
        }

        return match ((string) $request->query('report_type', '')) {
            'client' => 'client',
            'vendor' => 'vendor',
            'cash_expense' => 'expense_head',
            default => 'none',
        };
    }

    /**
     * How the range is cut up. The old page's "period" meant both the bucket and
     * the window around a base date; when a link keeps only that, it is read as
     * the bucket and the window is derived the way that page derived it.
     */
    private function reportUnit(Request $request): string
    {
        $unit = (string) $request->query('period_unit', '');

        if (array_key_exists($unit, CashflowAnalysis::UNITS)) {
            return $unit;
        }

        return match ((string) $request->query('period', '')) {
            'quarter' => 'quarter',
            'year' => 'year',
            default => 'month',
        };
    }

    /**
     * The range the report covers.
     *
     * Explicit dates win. Otherwise a link carrying the old page's period and
     * base date is honoured exactly as that page honoured it, and failing both,
     * the report opens on the year to date — a year of months is what an
     * accountant reads, and a single month answers almost nothing.
     *
     * @return array{0: string, 1: string}
     */
    private function reportWindow(Request $request, string $unit): array
    {
        /* Through DateRanges, never straight into Carbon: a link or a saved view
           can carry "all" where a day belongs, and a filter must not be able to
           take the page down. A value that is not a date is no date, so the
           window falls back to its own default instead of throwing. */
        $from = DateRanges::normalise($request->query('date_from'));
        $to = DateRanges::normalise($request->query('date_to'));

        if ($from || $to) {
            $today = DateRanges::today();

            return [
                $from ?: $today->copy()->startOfYear()->toDateString(),
                $to ?: $today->toDateString(),
            ];
        }

        $legacy = (string) $request->query('period', '');
        $base = $request->query('date');

        $base = DateRanges::normalise($base);

        if ($base || in_array($legacy, ['day', 'week', 'month', 'quarter', 'year'], true)) {
            $date = $base ? Carbon::parse($base) : DateRanges::today();

            [$start, $end] = match ($legacy) {
                'day' => [$date->copy()->startOfDay(), $date->copy()->endOfDay()],
                'week' => [$date->copy()->startOfWeek(), $date->copy()->endOfWeek()],
                'quarter' => [$date->copy()->startOfQuarter(), $date->copy()->endOfQuarter()],
                'year' => [$date->copy()->startOfYear(), $date->copy()->endOfYear()],
                default => [$date->copy()->startOfMonth(), $date->copy()->endOfMonth()],
            };

            return [$start->toDateString(), $end->toDateString()];
        }

        $today = DateRanges::today();

        return [
            $unit === 'year'
                ? $today->copy()->subYears(4)->startOfYear()->toDateString()
                : $today->copy()->startOfYear()->toDateString(),
            $today->toDateString(),
        ];
    }

    /**
     * Give every cell the link that opens the rows behind it.
     *
     * This is the difference between a report and a print-out: the accountant
     * does not have to believe the total, they can open it — filtered to the
     * same dimension value and the same dates the figure was summed over.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function decorateReport(array $report, array $filters): array
    {
        $analysis = app(CashflowAnalysis::class);
        $dimension = $report['dimension'];
        $ledger = fn (array $query) => route('cashflows.index', $query);

        foreach ($report['rows'] as $rowIndex => $row) {
            $report['rows'][$rowIndex]['url'] = $ledger(
                $analysis->ledgerQuery($filters, $dimension, null, $row['value'])
            );

            foreach ($row['cells'] as $cellIndex => $cell) {
                $report['rows'][$rowIndex]['cells'][$cellIndex]['url'] = $ledger(
                    $analysis->ledgerQuery($filters, $dimension, $cell['period'], $row['value'])
                );
            }
        }

        foreach ($report['totals']['cells'] as $cellIndex => $cell) {
            $report['totals']['cells'][$cellIndex]['url'] = $ledger(
                $analysis->ledgerQuery($filters, $dimension, $cell['period'], null, false)
            );
        }

        $report['url'] = $ledger($analysis->ledgerQuery($filters, $dimension, null, null, false));
        $report['filters'] = app(CashflowFilters::class)->toQuery($filters);

        /* Which currency the figures on this sheet are in — '' when the window
           holds more than one, because a range that adds rupees to dollars has
           no single unit to sign, and the page says so instead. */
        $report['money_currency'] = count($report['currencies']) === 1 ? $report['currencies'][0] : '';

        return $report;
    }

    private function recalculateAccountLedger(int $accountId): void
    {
        CashflowLedger::recalculateAccount($accountId);
    }

    private function sharedData(): array
    {
        return $this->pickers->shared();
    }

    private function masterOptions(string $group, array $fallback = [], bool $activeOnly = true): array
    {
        return $this->pickers->masterOptions($group, $fallback, $activeOnly);
    }

    private function masterKeys(string $group, array $fallback): array
    {
        return $this->pickers->masterKeys($group, $fallback);
    }

    private function clients()
    {
        return $this->pickers->clients();
    }

    private function vendors()
    {
        return $this->pickers->vendors();
    }

    private function officeServices()
    {
        return $this->pickers->officeServices();
    }

    private function employees()
    {
        return $this->pickers->employees();
    }

    private function clientModelAvailable(): bool
    {
        return $this->pickers->clientModelAvailable();
    }

    private function vendorModelAvailable(): bool
    {
        return $this->pickers->vendorModelAvailable();
    }
}

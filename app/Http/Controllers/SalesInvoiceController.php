<?php

namespace App\Http\Controllers;

use App\Helpers\DateRanges;
use App\Models\CashflowAccount;
use App\Models\CashflowCategory;
use App\Models\CashflowEntry;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceAttachment;
use App\Models\SalesInvoiceItem;
use App\Models\SalesInvoiceReminder;
use App\Models\SavedView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use App\Mail\SalesInvoiceMail;
use App\Models\SalesInvoiceSend;
use App\Services\OfficeBriefing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Services\CashflowLedger;
use App\Services\CashInvoiceConversion;
use App\Services\CashInvoiceDeletion;
use App\Services\ClientInvoiceSnapshot;
use App\Services\ProjectProducts;
use App\Services\SalesInvoiceFilters;
use App\Services\SalesInvoiceAdjustment;
use App\Services\SalesInvoiceChangeAudit;
use App\Services\SalesInvoicePaymentReversal;
use App\Services\SalesInvoicePaymentReassignment;
use App\Services\SalesInvoiceDependentLinks;
use App\Services\SalesInvoiceConversionEdit;
use App\Services\TaxInvoiceConversionDeletion;
use App\Services\SavedViews;
use App\Rules\ValidGstin;

class SalesInvoiceController extends Controller
{
    /** Saved views belong to the screen that saved them. */
    private const VIEW_MODULE = 'sales-invoices';

    /**
     * What the listing's bulk bar can do to a selection.
     *
     * Each is the same change a row action makes, applied to many rows — there is
     * no second implementation of "mark sent" or "show in portal" here, only a
     * loop around the same one. `delete_drafts` is the odd one out and says so:
     * it refuses anything that has left draft, because a sent invoice is a
     * document the client already has.
     */
    private const BULK_ACTIONS = [
        'remind' => 'Log a reminder',
        'mark_sent' => 'Mark sent (and show in portal)',
        'portal_on' => 'Show in client portal',
        'portal_off' => 'Hide from client portal',
        'delete_drafts' => 'Delete drafts only',
    ];

    /** The saved view a link asked for, as the query string it was saved with. */
    public function index(Request $request): View
    {
        // Jumping back into a saved view re-runs its filters.
        if ($savedQuery = $this->resolveSavedView($request)) {
            return redirect()->route('sales-invoices.index', $savedQuery);
        }

        $filters = app(SalesInvoiceFilters::class)->fromRequest($request);

        /* The figures, the page totals and the rows each get a query of their own.
           That is not tidiness: `withCount`/`withMax`/`withSum` write
           `sales_invoices.*` and correlated subqueries into the **column list**, and
           `selectRaw` appends to that list — an aggregate beside non-aggregated
           columns is MySQL 1140 (`only_full_group_by`) on any host that runs with
           the mode on, which the office's does. A query with no columns of its own
           takes one aggregate select cleanly.

           The money rule is the model's (`receivedSql()`), so the tile, the chip, the
           row and the CSV all count the same money. */
        /* One document, one claim on the money: a proforma that has become a
           tax invoice is not a receivable, and this clause is what every sum
           below says that with. */
        $invoiceTotal = SalesInvoice::receivableSql();
        $receivedSql = SalesInvoice::receivedSql();
        $payableSql = SalesInvoice::payableSql();
        $remaining = Schema::hasColumn('sales_invoices', 'tax_converted_total_amount') ? " or {$invoiceTotal} > 0.0005" : '';
        $live = "(sales_invoices.invoice_type <> 'proforma' or sales_invoices.converted_invoice_id is null{$remaining})";

        $figures = $this->filteredQuery($filters)->reorder()->selectRaw(
            'coalesce(sum(case when sales_invoices.invoice_type in (\'tax\', \'cash\')'
                ." and sales_invoices.status <> 'cancelled' then {$invoiceTotal} else 0 end), 0) as sales"
            .', coalesce(sum(case when sales_invoices.invoice_type = \'proforma\''
                ." and {$live} and sales_invoices.status <> 'cancelled'"
                .' then '.$invoiceTotal.' else 0 end), 0) as potential'
            .', coalesce(sum(case when '.$live.' then '.$receivedSql.' else 0 end), 0) as received'

            /* What is owed is the Balance column, summed — the same rule as the
               row beside it. A draft is money the office has recorded, not money
               that vanishes: the tax invoice a conversion creates starts as one
               with the advance already on it. Only a cancellation takes a document
               out of what is owed. The payable spells in the model's SQL — credits
               and debits net into it, so the tile and the card agree. */
            .", coalesce(sum(case when {$live} and {$receivedSql} < {$payableSql} - 0.0005"
                ." and sales_invoices.status <> 'cancelled' then {$payableSql} - {$receivedSql} else 0 end), 0) as outstanding"
            .', coalesce(sum(case when sales_invoices.due_date is not null and sales_invoices.due_date < ?'
                ." and sales_invoices.status not in ('draft', 'cancelled')"
                ." and {$live} and {$receivedSql} < {$payableSql} - 0.0005"
                ." then {$payableSql} - {$receivedSql} else 0 end), 0) as overdue"
        )
            ->addBinding([now()->toDateString()], 'select')
            ->first();

        $stats = [
            /* Sales are the tax invoices. A proforma is potential revenue until
               one is raised from it, and neither after that. */
            'sales' => (float) ($figures->sales ?? 0),
            'potential' => (float) ($figures->potential ?? 0),
            'received' => (float) ($figures->received ?? 0),
            'outstanding' => (float) ($figures->outstanding ?? 0),
            'overdue' => (float) ($figures->overdue ?? 0),
            /* How many are still drafts — across the module, not the filtered
               set, because the chip that asks for drafts is the one that makes
               them the filtered set. */
            'drafts' => SalesInvoice::query()->where('status', 'draft')->count(),
        ];

        /* What the footer says is owed: one query of its own, so the listing's own
           reads (`withReceived`, the payment count, the reminder count) never stand
           in front of it. */
        $totals = $this->filteredQuery($filters)->reorder()->selectRaw(
            "coalesce(sum(case when {$live} then {$invoiceTotal} else 0 end), 0) as counted"
            .", coalesce(sum(case when {$live} then {$receivedSql} else 0 end), 0) as received"
            .", coalesce(sum(case when {$live} and {$receivedSql} < {$payableSql} - 0.0005"
                ." and sales_invoices.status <> 'cancelled' then {$payableSql} - {$receivedSql} else 0 end), 0) as outstanding"
        )->first();

        $pageTotals = [
            'counted' => (float) ($totals->counted ?? 0),
            'received' => (float) ($totals->received ?? 0),
            'outstanding' => (float) ($totals->outstanding ?? 0),
        ];

        $invoices = $this->filteredQuery($filters)
            ->withReceived()
            ->withCount('payments')
            ->when(Schema::hasTable('cashflow_allocations'), fn ($query) => $query->withCount('cashflowAllocations'))
            ->withReminders()
            ->latest('invoice_date')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('sales_invoices.index', array_merge($this->sharedData(), [
            'invoices' => $invoices,
            'stats' => $stats,
            'pageTotals' => $pageTotals,
            'chipCounts' => $this->chipCounts($filters, $invoices->total()),
            'appliedChips' => app(SalesInvoiceFilters::class)->applied($filters),
            'dateRanges' => DateRanges::presets(),
            'dateRangeLabels' => DateRanges::LABELS,
            'activeRange' => DateRanges::keyOf($filters['dateFrom'] ?? null, $filters['dateTo'] ?? null),
            'savedViews' => app(SavedViews::class)->forUser(Auth::id(), self::VIEW_MODULE),
            'ageingBuckets' => SalesInvoice::ageingBuckets(),
            'paymentLabels' => SalesInvoiceFilters::PAYMENT_LABELS,
            'chaseLabels' => SalesInvoiceFilters::CHASE_LABELS,
            'reminderChannels' => SalesInvoiceReminder::channelOptions(),
            'accounts' => $this->accounts(),
            'receiptCategories' => $this->receiptCategories(),
            'bulkActions' => self::BULK_ACTIONS,
            ...$filters,
        ]));
    }

    /**
     * The rows the filters ask for.
     *
     * One query builder, used by the list, the figures and the CSV — a file
     * exported from a screen has to contain the rows that screen is showing.
     *
     * @param  array<string, mixed>  $filters
     */
    private function filteredQuery(array $filters)
    {
        $with = ['items'];
        if (Schema::hasColumn('sales_invoices', 'converted_invoice_id')) { $with[] = 'sourceInvoice'; }
        if ($this->clientAvailable()) { $with[] = 'client'; }
        if ($this->projectAvailable()) { $with[] = 'project'; }

        return app(SalesInvoiceFilters::class)->apply(SalesInvoice::query()->with($with), $filters);
    }

    /**
     * The list as the accountant's spreadsheet.
     *
     * Raw numbers (two decimals, no symbols, no grouping), a UTF-8 byte-order
     * mark so Excel reads the rupee sign, and a header that says what the file
     * is and which filters were on when it was taken — a file that leaves the
     * app has to explain itself a year later.
     */
    public function export(Request $request): StreamedResponse
    {
        $filters = app(SalesInvoiceFilters::class)->fromRequest($request);
        $selected = $this->selectedIds($request);

        $query = $this->filteredQuery($filters)->withReceived();

        /* "Export the selected rows" is the same file as the screen's, narrowed to
           what was ticked — a second exporter is how the two files start disagreeing. */
        if ($selected !== []) {
            $query->whereIn('sales_invoices.id', $selected);
        }

        $rows = $query->latest('invoice_date')->latest('id')->get();
        $labels = app(SalesInvoiceFilters::class)->labels($filters);
        $applied = app(SalesInvoiceFilters::class)->applied($filters);

        return response()->streamDownload(function () use ($rows, $applied, $labels, $selected) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            $row = fn (array $cells) => fputcsv($out, $cells);

            $row(['Sales invoices']);
            $row(['Taken', now()->format('d M Y H:i')]);
            $row(['Rows', $rows->count()]);
            $row(['Filtered by', $this->filteredByLine($selected, $applied, $labels)]);
            $row([]);

            $row([
                'Invoice', 'Type', 'Date', 'Due', 'Client', 'GSTIN', 'Project', 'Currency',
                'Total', 'Received', 'Balance', 'State', 'Days late', 'Portal',
            ]);

            $money = fn ($value) => \App\Helpers\CommonHelper::decimal($value);

            foreach ($rows as $invoice) {
                $row([
                    $invoice->invoice_number,
                    $invoice->typeLabel(),
                    optional($invoice->invoice_date)->format('Y-m-d'),
                    optional($invoice->due_date)->format('Y-m-d'),
                    $invoice->client_company_name,
                    $invoice->client_gstin,
                    $invoice->project?->project_number,
                    $invoice->currency,
                    $money($invoice->receivableTotal()),
                    $money($invoice->receivedAmount()),
                    $money($invoice->balanceDue()),
                    $invoice->stateLabel(),
                    $invoice->daysOverdue() ?: '',
                    $invoice->show_client_portal ? 'Visible' : 'Hidden',
                ]);
            }
        }, 'sales-invoices-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Record a receipt against the invoice.
     *
     * The money lives in the cashflow ledger — that is where the bank line is
     * reconciled and where the client's statement is built from — so this writes
     * an entry linked to the invoice (`sales_invoice_id`) instead of a second,
     * private number on the invoice itself. The invoice's balance is then what
     * the ledger says, here and on the client's statement.
     */
    public function recordPayment(Request $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,3', 'min:0.001'],
            'entry_date' => ['required', 'date'],
            'account_id' => ['required', 'integer', 'exists:cashflow_accounts,id'],
            'category_id' => ['nullable', 'integer', 'exists:cashflow_categories,id'],
            'accounting_status' => ['required', Rule::in(array_keys(CashflowEntry::accountingStatusOptions()))],
            'payment_mode' => ['nullable', Rule::in(array_keys(CashflowEntry::paymentModeOptions()))],
            'bank_reference_number' => ['nullable', 'string', 'max:191'],
            'particular' => ['nullable', 'string', 'max:191'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $entry = new CashflowEntry();
        $entry->entry_date = $data['entry_date'];
        $entry->particular = ($data['particular'] ?? null) ?: 'Receipt against '.$salesInvoice->invoice_number;
        $entry->transaction_type = 'credit';
        $entry->credit_amount = round((float) $data['amount'], 3);
        $entry->debit_amount = 0;
        $entry->currency = in_array($salesInvoice->currency, array_keys(CashflowEntry::currencyOptions()), true)
            ? $salesInvoice->currency
            : 'INR';
        $entry->account_id = $data['account_id'];
        $entry->category_id = $data['category_id'] ?? null;
        $entry->payment_mode = CashflowEntry::normalisePaymentMode($data['payment_mode'] ?? null);
        $entry->bank_reference_number = $data['bank_reference_number'] ?? null;
        $entry->notes = $data['notes'] ?? null;
        $entry->invoice_bill_number = $salesInvoice->invoice_number;
        $entry->client_id = $salesInvoice->client_id;
        $entry->related_party_type = 'client';
        $entry->related_party_name = $salesInvoice->client_company_name;
        $entry->sales_invoice_id = $salesInvoice->id;
        $entry->accounting_status = $data['accounting_status'];
        $entry->created_by = Auth::id();

        if (Schema::hasColumn('cashflow_entries', 'project_id')) {
            $entry->project_id = $salesInvoice->project_id;
        }

        DB::transaction(function () use ($entry, $salesInvoice) {
            $invoice = SalesInvoice::whereKey($salesInvoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->isSuperseded() || $invoice->status === 'cancelled') {
                throw ValidationException::withMessages(['amount' => 'Record this receipt against the active invoice, not a converted or cancelled PI.']);
            }
            foreach (['invoice_number', 'currency', 'client_id', 'client_company_name', 'project_id'] as $field) {
                if ((string) $invoice->getRawOriginal($field) !== (string) $salesInvoice->getRawOriginal($field)) {
                    throw ValidationException::withMessages(['amount' => 'The invoice or its currency/ownership changed. Reload it before recording this receipt.']);
                }
            }
            $entry->save();
            CashflowLedger::recalculateAccount($entry->account_id);
        });

        $this->refreshInvoiceMoney($salesInvoice);
        if ($workflow = $salesInvoice->project?->workflow) {
            app(\App\Services\ProjectWorkflowGates::class)->evaluateAll($workflow, Auth::id());
        }

        return back()->with('success', 'Receipt of '.\App\Helpers\CommonHelper::amount($entry->credit_amount, $entry->currency)
            .' recorded against '.$salesInvoice->invoice_number.'.');
    }

    /** The list's own "make it visible / hide it" switch. */
    public function togglePortal(SalesInvoice $salesInvoice): RedirectResponse
    {
        $salesInvoice->update(['show_client_portal' => ! $salesInvoice->show_client_portal]);

        return back()->with('success', $salesInvoice->show_client_portal
            ? $salesInvoice->invoice_number.' is visible in the client portal.'
            : $salesInvoice->invoice_number.' is hidden from the client portal.');
    }

    /**
     * A copy of the invoice, as a fresh draft.
     *
     * Same client, same items, same terms — a new number and no money against
     * it. This is how a repeating order is billed, and how a wrong invoice is
     * re-issued without retyping eight line items.
     */
    public function duplicate(SalesInvoice $salesInvoice): RedirectResponse
    {
        $copy = DB::transaction(function () use ($salesInvoice) {
            $expectedProjectId = (int) $salesInvoice->project_id;
            app(ProjectProducts::class)->prepareSalesChange([$expectedProjectId]);
            $salesInvoice = SalesInvoice::whereKey($salesInvoice->id)->lockForUpdate()->firstOrFail();
            if ((int) $salesInvoice->project_id !== $expectedProjectId) {
                throw ValidationException::withMessages(['invoice' => 'The invoice project changed. Reload before copying.']);
            }
            $auto = $this->eligibleForAutoRounding($salesInvoice->invoice_type, $salesInvoice->currency);
            $copy = $this->copyInvoice($salesInvoice, [
                'invoice_number' => $this->makeInvoiceNumber($salesInvoice->invoice_type),
                'status' => 'draft',
                'amount_paid' => 0,
                'balance_amount' => (float) $salesInvoice->total_amount,
                'auto_round_total' => $auto,
                'public_token' => null,
                'sent_at' => null,
                'accepted_at' => null,
                'cancelled_at' => null,
                'notes' => trim('Copy of '.$salesInvoice->invoice_number.'. '.($salesInvoice->notes ?? '')),
            ]);

            if ($auto) {
                $precision = $copy->invoice_type === 'tax' ? 2 : 3;
                $beforeRoundOff = round((float) $copy->total_amount - (float) $copy->round_off, $precision);
                $adjustment = $this->rupeeRoundOff($beforeRoundOff, $precision);
                $total = round($beforeRoundOff + $adjustment, $precision);
                $copy->update(['round_off' => $adjustment, 'total_amount' => $total, 'balance_amount' => $total,
                    'amount_in_words' => $this->amountInWords($total, $copy->currency)]);
            }

            return $copy;
        });

        return redirect()->route('sales-invoices.edit', $copy)
            ->with('success', $copy->invoice_number.' created as a draft copy of '.$salesInvoice->invoice_number.'.');
    }

    /**
     * A proforma becomes a tax invoice.
     *
     * The office raises a proforma to ask for the money and a tax invoice once
     * it is agreed; making the second one by hand is where the two start
     * disagreeing about quantities. The proforma is left alone (it is the
     * document the client was shown) and the tax invoice opens for review.
     */
    public function convert(Request $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        if ($salesInvoice->invoice_type !== 'proforma') {
            return back()->with('error', $salesInvoice->invoice_number.' is not a proforma invoice.');
        }

        /* A cancelled document is not a document: it owes nothing and stands for
           nothing, so there is nothing to re-issue. */
        if ($salesInvoice->status === 'cancelled') {
            return back()->with('error', $salesInvoice->invoice_number
                .' is cancelled — bring it back to life before raising a tax invoice from it.');
        }

        if ($already = $salesInvoice->convertedInvoice) {
            return back()->with('error', $salesInvoice->invoice_number.' has already become '
                .$already->invoice_number.'. A proforma becomes one tax invoice — edit that one, '
                .'or duplicate this proforma as a draft if a second document is really needed.');
        }

        /* The check above is the message; this one is the rule. A conversion is
           two clicks apart at worst, and the lock is what stops the second one
           from raising a second tax invoice from the same proforma. */
        $tax = DB::transaction(function () use ($salesInvoice) {
            $expectedProjectId = (int) $salesInvoice->project_id;
            app(ProjectProducts::class)->prepareSalesChange([$expectedProjectId]);
            $proforma = SalesInvoice::query()->whereKey($salesInvoice->getKey())->lockForUpdate()->first();
            if ($proforma && (int) $proforma->project_id !== $expectedProjectId) {
                throw ValidationException::withMessages(['invoice' => 'The invoice project changed. Reload before converting.']);
            }

            if (! $proforma || $proforma->invoice_type !== 'proforma' || $proforma->converted_invoice_id
                || $proforma->status === 'cancelled' || $proforma->cashConvertibleRemaining() <= 0) {
                return null;
            }

            // A tax invoice can only claim whole paise. Never silently change
            // the PI's agreed claim to make it fit that legal document.
            $claim = $proforma->receivableTotal();
            if (abs($claim - round($claim, 2)) > 0.0005) {
                return 'precision';
            }

            $tax = $proforma->hasMonetaryConversions() ? $this->remainderTaxInvoice($proforma) : $this->copyInvoice($proforma, [
                'invoice_type' => 'tax',
                'invoice_number' => $this->makeInvoiceNumber('tax'),
                // This continues an existing claim; never re-round it on conversion.
                'auto_round_total' => false,
                /* The conversion continues the document rather than restarting
                   it: whatever the proforma had reached — sent, accepted — the
                   tax invoice has reached too, and it is chased on the same due
                   date. A draft proforma still becomes a draft tax invoice. */
                'status' => $proforma->status,
                'amount_paid' => 0,
                'public_token' => null,
                'sent_at' => $proforma->sent_at,
                'accepted_at' => $proforma->accepted_at,
                'cancelled_at' => null,
                'notes' => trim('Converted from '.$proforma->invoice_number.'. '.($proforma->notes ?? '')),
            ]);

            if (! $proforma->hasMonetaryConversions()) {
                // Recalculate the tax document at paise precision, retaining the
                // three-place rates. Reconcile the difference in round-off, not
                // in the claim or the receipts that are about to move across.
                $rows = $tax->items()->orderBy('sort_order')->get()->map(fn ($item) => $item->toArray())->all();
                $tax->round_off = 0;
                $tax->save();
                $this->syncItemsAndTotals($tax, $rows);
                $tax->refresh();
                $adjustment = round($claim - (float) $tax->total_amount, 2);
                $tax->update(['round_off' => $adjustment, 'total_amount' => $claim,
                    'balance_amount' => $claim, 'amount_in_words' => $this->amountInWords($claim, $tax->currency)]);
            }

            $taxBase = $proforma->cashConvertibleRemaining();
            $this->moveAdvanceTo($proforma, $tax);

            $proforma->converted_invoice_id = $tax->id;
            if (Schema::hasColumn('sales_invoices', 'tax_converted_total_amount')) {
                $proforma->tax_converted_base_amount = $taxBase;
                $proforma->tax_converted_total_amount = $claim;
                $tax->conversion_source_rate = 1;
                $tax->save();
            }
            $proforma->save();
            $this->refreshInvoiceMoney($proforma);

            return $tax;
        });

        if ($tax === 'precision') {
            return back()->with('error', 'This PI has a three-decimal remaining claim that cannot be represented on a two-decimal tax invoice. Ask Accounts to review the PI or reverse a cash conversion before trying again; no invoice or receipt was changed.');
        }
        if (! $tax) {
            return back()->with('error', 'This PI has no available remainder to tax invoice, or was already converted.');
        }

        return redirect()->route($tax->source_proforma_id ? 'sales-invoices.show' : 'sales-invoices.edit', $tax)
            ->with('success', $tax->invoice_number.' created from proforma '.$salesInvoice->invoice_number
                .'. The advance and every receipt filed against the proforma moved to it.');
    }

    public function convertCash(Request $request, SalesInvoice $salesInvoice, CashInvoiceConversion $conversion): RedirectResponse
    {
        $data = $request->validate([
            'conversion_mode' => ['required', Rule::in(['amount', 'percent'])],
            'conversion_value' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'transfer_received' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
        ]);
        $cash = DB::transaction(function () use ($salesInvoice, $data, $conversion) {
            $expectedProjectId = (int) $salesInvoice->project_id;
            app(ProjectProducts::class)->prepareSalesChange([$expectedProjectId]);
            $pi = SalesInvoice::whereKey($salesInvoice->id)->lockForUpdate()->firstOrFail();
            if ((int) $pi->project_id !== $expectedProjectId) {
                throw ValidationException::withMessages(['invoice' => 'The invoice project changed. Reload before converting.']);
            }
            $plan = $conversion->plan($pi, $data['conversion_mode'], (float) $data['conversion_value']);
            $cash = $pi->replicate(['created_at', 'updated_at', 'converted_invoice_id', 'cash_converted_base_amount', 'cash_converted_total_amount',
                'tax_converted_base_amount', 'tax_converted_total_amount', 'conversion_source_rate']);
            $cash->fill(['invoice_type' => 'cash', 'invoice_number' => $this->makeInvoiceNumber('cash'),
                'auto_round_total' => false, 'public_token' => null, 'source_proforma_id' => $pi->id, 'conversion_base_amount' => $plan['amount'],
                'conversion_total_amount' => $plan['gross_consumed'], 'gst_type' => 'none', 'seller_gstin' => null,
                'seller_pan' => null, 'client_gstin' => null, 'client_pan' => null, 'place_of_supply' => null,
                'subtotal' => $plan['amount'], 'taxable_amount' => $plan['amount'], 'total_amount' => $plan['amount'],
                'cgst_amount' => 0, 'sgst_amount' => 0, 'igst_amount' => 0, 'discount_type' => 'amount',
                'discount_value' => 0, 'discount_amount' => 0, 'freight_amount' => 0, 'packing_amount' => 0,
                'other_charges' => 0, 'round_off' => 0, 'amount_paid' => 0, 'balance_amount' => $plan['amount'],
                'amount_in_words' => $this->amountInWords($plan['amount'], $pi->currency),
                'terms_conditions' => $pi->terms_conditions === SalesInvoice::defaultTerms() ? SalesInvoice::defaultTerms(true) : $pi->terms_conditions,
                'created_by' => Auth::id()]);
            if (Schema::hasColumn('sales_invoices', 'conversion_source_rate')) $cash->conversion_source_rate = 1;
            $cash->save();
            $cash->items()->create(['product_name' => 'Amount against '.$pi->invoice_number, 'quantity' => 1,
                'unit' => 'lot', 'unit_price' => $plan['amount'], 'gross_amount' => $plan['amount'],
                'taxable_amount' => $plan['amount'], 'line_total' => $plan['amount'], 'gst_percent' => 0,
                'discount_percent' => 0, 'discount_amount' => 0, 'cgst_amount' => 0, 'sgst_amount' => 0, 'igst_amount' => 0, 'sort_order' => 1]);
            $conversion->transferReceipts($pi, $cash, (float) $data['transfer_received']);
            $pi->cash_converted_base_amount = round((float) $pi->cash_converted_base_amount + $plan['amount'], 3);
            $pi->cash_converted_total_amount = round((float) $pi->cash_converted_total_amount + $plan['gross_consumed'], 3);
            // A retained advance stays on a zero-remainder PI rather than disappearing
            // from receivables/opening-credit reports when the PI is superseded.
            if ($plan['full'] && abs($pi->receivedAmount()) < 0.001) {
                $pi->converted_invoice_id = $cash->id;
            }
            $pi->save();
            $this->refreshInvoiceMoney($pi);
            $this->refreshInvoiceMoney($cash);
            if ($workflow = $pi->project?->workflow) {
                app(\App\Services\ProjectWorkflowGates::class)->evaluateAll($workflow, Auth::id());
            }
            return $cash;
        });
        return redirect()->route('sales-invoices.show', $cash)->with('success', 'Cash invoice created. Only the selected receipts were transferred; any PI remainder stays open.');
    }

    private function remainderTaxInvoice(SalesInvoice $pi): SalesInvoice
    {
        $ratio = $pi->cashConvertibleRemaining() / $pi->cashConvertibleTotal();
        $items = $pi->items()->get();
        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['invoice' => 'This PI has no item lines to prorate. Ask Accounts to check the PI before converting it.']);
        }
        $tax = $pi->replicate(['created_at', 'updated_at', 'converted_invoice_id', 'cash_converted_base_amount', 'cash_converted_total_amount',
            'tax_converted_base_amount', 'tax_converted_total_amount', 'conversion_source_rate']);
        $tax->fill(['invoice_type' => 'tax', 'invoice_number' => $this->makeInvoiceNumber('tax'), 'public_token' => null,
            'auto_round_total' => false, 'source_proforma_id' => $pi->id, 'amount_paid' => 0, 'created_by' => Auth::id()]);
        foreach (['discount_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'freight_amount', 'packing_amount', 'other_charges'] as $field) {
            $tax->$field = round((float) $pi->$field * $ratio, 2);
        }
        // Preserve percentage discounts; a fixed discount reduces with the claim.
        if ($tax->discount_type !== 'percent') $tax->discount_value = $tax->discount_amount;
        $tax->total_amount = $pi->receivableTotal();
        $tax->balance_amount = $tax->total_amount;
        $tax->amount_in_words = $this->amountInWords((float) $tax->total_amount, $tax->currency);
        $tax->save();

        // Keep the ordered product identity, quantities, units, HSN, descriptions,
        // GST rates and project-product references. This is a financial proration,
        // not a new physical order: do not sync the reduced rates into the project.
        // Carry cents across rows rather than independently rounding every row.
        $running = $scaled = array_fill_keys(['taxable_amount', 'discount_amount', 'cgst_amount', 'sgst_amount', 'igst_amount'], 0.0);
        $subtotal = $lineTaxable = 0.0;
        foreach ($items as $item) {
            $line = $item->replicate(['created_at', 'updated_at']);
            $line->sales_invoice_id = $tax->id;
            $line->unit_price = round((float) $item->unit_price * $ratio, 3);
            foreach (array_keys($running) as $field) {
                $running[$field] += (float) $item->$field;
                $next = round($running[$field] * $ratio, 2);
                $line->$field = round($next - $scaled[$field], 2);
                $scaled[$field] = $next;
            }
            $line->gross_amount = round((float) $line->taxable_amount + (float) $line->discount_amount, 2);
            // A legal tax line must still equal quantity × its three-place rate.
            // Try the closest representable rate to the allocated gross; if even
            // that cannot express it, abort the transaction rather than issue an
            // internally inconsistent invoice or silently change the PI claim.
            $quantity = (float) $line->quantity;
            if (abs(round($quantity * (float) $line->unit_price, 2) - (float) $line->gross_amount) > 0.005 && $quantity > 0) {
                $line->unit_price = round((float) $line->gross_amount / $quantity, 3);
            }
            if (abs(round($quantity * (float) $line->unit_price, 2) - (float) $line->gross_amount) > 0.005) {
                throw ValidationException::withMessages(['invoice' => 'The remaining claim cannot be expressed by the original item quantities and three-decimal rates on a tax invoice. Review the PI or cash conversion with Accounts; no invoice or receipt was changed.']);
            }
            $line->line_total = round((float) $line->taxable_amount + (float) $line->cgst_amount + (float) $line->sgst_amount + (float) $line->igst_amount, 2);
            $line->save();
            $subtotal += (float) $line->gross_amount;
            $lineTaxable += (float) $line->taxable_amount;
        }
        $tax->subtotal = round($subtotal, 2);
        $tax->taxable_amount = round($lineTaxable - (float) $tax->discount_amount, 2);
        // Preserve the exact outstanding claim, including original round-off and
        // cumulative cash-conversion rounding. Never bill the cash portion twice.
        $tax->round_off = round((float) $tax->total_amount - (float) $tax->taxable_amount
            - (float) $tax->cgst_amount - (float) $tax->sgst_amount - (float) $tax->igst_amount
            - (float) $tax->freight_amount - (float) $tax->packing_amount - (float) $tax->other_charges, 2);
        $tax->save();
        return $tax;
    }

    /**
     * One advance, one document.
     *
     * The proforma asked for the money; the tax invoice is what is owed. So the
     * opening figure the office typed on the proforma and every receipt filed
     * against it in the ledger move across, and both balances are recomputed from
     * the one money rule (`receivedAmount()`), because a stored balance that
     * disagrees with the rule is the whole bug this module keeps having.
     */
    private function moveAdvanceTo(SalesInvoice $proforma, SalesInvoice $tax): void
    {
        $opening = round((float) $proforma->amount_paid, 3);

        if ($opening > 0) {
            $tax->amount_paid = round((float) $tax->amount_paid + $opening, 3);
            $proforma->amount_paid = 0;
            $tax->save();
            $proforma->save();
        }

        if (Schema::hasColumn('cashflow_entries', 'sales_invoice_id')) {
            CashflowEntry::query()->customerMoney()
                ->where('sales_invoice_id', $proforma->id)
                ->update(['sales_invoice_id' => $tax->id]);
        }
        if (Schema::hasTable('cashflow_allocations')) {
            DB::table('cashflow_allocations')
                ->where('sales_invoice_id', $proforma->id)
                ->whereIn('cashflow_entry_id', CashflowEntry::query()->customerMoney()->select('id'))
                ->update([
                    'sales_invoice_id' => $tax->id,
                    'document_currency' => $tax->currency,
                    'updated_at' => now(),
                ]);
        }

        $this->refreshInvoiceMoney($tax);
        $this->refreshInvoiceMoney($proforma);
    }

    /** Everything but the money and the documents, carried onto a new invoice. */
    private function copyInvoice(SalesInvoice $source, array $overrides): SalesInvoice
    {
        /* The link is never copied: a duplicate is a new document, and a
           proforma copy is not "already converted" to anything. */
        $copy = $source->replicate(['created_at', 'updated_at', 'converted_invoice_id', 'source_proforma_id', 'conversion_base_amount', 'conversion_total_amount',
            'cash_converted_base_amount', 'cash_converted_total_amount', 'tax_converted_base_amount', 'tax_converted_total_amount', 'conversion_source_rate']);
        $copy->fill($overrides);
        if ($source->source_proforma_id) {
            $copy->project_id = null;
        }
        $copy->created_by = Auth::id();
        $copy->save();

        foreach ($source->items as $item) {
            $line = $item->replicate(['created_at', 'updated_at']);
            $line->sales_invoice_id = $copy->id;
            $line->save();
        }

        /* A copy is a document like any other: a proforma that becomes a tax
           invoice, and a duplicate the office is about to edit, both carry
           lines the project's products follow. Materialised here rather than
           left to the copy's first save, because the office may never make
           one — the document already exists. */
        if (! $source->source_proforma_id) {
            app(ProjectProducts::class)->fromSalesInvoice($copy);
        }

        return $copy;
    }

    /** Keep the stored balance in step with the money rule. */
    private function refreshInvoiceMoney(SalesInvoice $invoice): void
    {
        $invoice->unsetRelation('payments')->refresh();

        $balance = $invoice->balanceDue();

        if (abs((float) $invoice->balance_amount - $balance) > 0.0005) {
            $invoice->forceFill(['balance_amount' => $balance])->saveQuietly();
        }
    }

    public function storeSavedView(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'is_shared' => ['nullable', 'boolean'],
        ]);

        app(SavedViews::class)->save(
            Auth::id(),
            self::VIEW_MODULE,
            $data['name'],
            $request->query(),
            $request->boolean('is_shared')
        );

        return back()->with('success', 'View "'.$data['name'].'" saved.');
    }

    public function destroySavedView(Request $request, SavedView $savedView): RedirectResponse
    {
        abort_unless((int) $savedView->user_id === (int) Auth::id(), 403);

        app(SavedViews::class)->delete(Auth::id(), $savedView->id);

        return back()->with('success', 'Saved view removed.');
    }

    /**
     * When the request carries ?saved_view=ID, the saved query is what should be
     * rendered — this turns it back into the URL the list already speaks.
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
            ->where('module', self::VIEW_MODULE)
            ->where(function ($query) {
                $query->where('user_id', Auth::id())->orWhere('is_shared', true);
            })
            ->find($id);

        return $view ? app(SavedViews::class)->queryFor($view) : [];
    }

    /**
     * How many rows each chip would show — asked of the same query the rows
     * come from, with that chip's own dimension reset.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    /**
     * The number each chip in the strip carries.
     *
     * A chip's count is the number of rows that chip would show, asked with the
     * rest of the view kept: "Proforma 12" on a month view is twelve proformas
     * in that month. Only the dimension the chip itself replaces is reset, so
     * the counts and the click agree. The strip is four chips plus the periods,
     * so this is four count queries — the payment, ageing and chase chips were
     * removed from the strip, and the thirteen counts behind them with them.
     *
     * @param  array<string, mixed>  $filters
     */
    private function chipCounts(array $filters, int $all): array
    {
        $count = fn (array $overrides) => $this->filteredQuery(array_merge($filters, $overrides))->count();

        $counts = [
            'all' => $all,
            'proforma' => $count(['type' => 'proforma']),
            'cash' => $count(['type' => 'cash']),
            'tax' => $count(['type' => 'tax']),
            'draft' => $count(['status' => 'draft']),
        ];

        /* The period chips replace the dates they own, and keep everything else. */
        foreach (DateRanges::presets() as $key => $range) {
            $counts[$key] = $count([
                'dateFrom' => $range['from'],
                'dateTo' => $range['to'],
            ]);
        }

        return $counts;
    }

    /** The accounts a receipt can land in. */
    private function accounts()
    {
        if (! Schema::hasTable('cashflow_accounts')) {
            return collect();
        }

        return CashflowAccount::query()->orderBy('account_name')->get();
    }

    /** Accounting classifications offered by the invoice receipt dialog. */
    private function receiptCategories()
    {
        if (! Schema::hasTable('cashflow_categories')) {
            return collect();
        }

        return CashflowCategory::query()
            ->where('is_active', true)
            ->whereIn('type', ['income', 'tax', 'other'])
            ->orderBy('name')
            ->get();
    }

    public function create(Request $request): View
    {
        $invoiceType = $request->query('type', 'proforma');
        if (! in_array($invoiceType, ['proforma', 'tax', 'cash'], true)) {
            $invoiceType = 'proforma';
        }

        $client = $this->clientFromRequest($request);
        $project = $this->projectFromRequest($request);

        if (! $client && $project && isset($project->client_id)) {
            $client = $this->clientById($project->client_id);
        }

        $invoice = new SalesInvoice(array_merge(SalesInvoice::defaultSellerDetails(), [
            'invoice_number' => $this->makeInvoiceNumber($invoiceType),
            'invoice_type' => $invoiceType,
            'status' => 'draft',
            'client_id' => $client ? $client->id : null,
            'project_id' => $project ? $project->id : null,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'valid_until' => now()->addDays(10)->toDateString(),
            'currency' => $client ? ($client->preferred_currency ?? 'INR') : 'INR',
            'gst_type' => 'intra_state',
            'auto_round_total' => true,
            'payment_terms' => '50% advance, balance before dispatch',
            'advance_required' => $invoiceType === 'proforma',
            'advance_percentage' => $invoiceType === 'proforma' ? 50 : null,
            'balance_before_dispatch' => $invoiceType === 'proforma',
            'payment_tolerance' => 0,
            'delivery_terms' => 'As mutually discussed',
            'dispatch_terms' => 'Dispatch after payment and approval confirmation',
            'terms_conditions' => SalesInvoice::defaultTerms($invoiceType === 'cash'),
            'show_client_portal' => false,
        ]));

        if ($client) {
            $invoice->fill($this->clientSnapshot($client));
        }

        $items = $this->itemsFromSource($project);
        $invoice->setRelation('items', collect($items));
        $invoice->setRelation('attachments', collect());

        return view('sales_invoices.form', array_merge($this->sharedData(), compact('invoice')));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $items = $data['items'] ?? [];
        unset($data['items'], $data['attachments']);

        $data = $this->prepareInvoiceData($request, $data);
        // A legacy API caller supplying a non-zero round-off is deliberately
        // using the existing manual adjustment, unless it requests auto mode.
        $auto = array_key_exists('auto_round_total', $data)
            ? (bool) $data['auto_round_total']
            : (float) $data['round_off'] === 0.0;
        $data['auto_round_total'] = $this->eligibleForAutoRounding($data['invoice_type'], $data['currency']) && $auto;
        $data['invoice_number'] = $data['invoice_number'] ?: $this->makeInvoiceNumber($data['invoice_type']);
        $data['created_by'] = Auth::id();

        $invoice = DB::transaction(function () use ($request, $data, $items) {
            app(ProjectProducts::class)->prepareSalesChange([$data['project_id'] ?? null]);
            $invoice = SalesInvoice::create($data);
            $this->syncItemsAndTotals($invoice, $items);
            $this->storeAttachments($request, $invoice);
            return $invoice;
        });

        $returnTo = app(\App\Services\ProjectWorkflowReturn::class)->from($request);
        return $returnTo
            ? redirect()->to($returnTo)->with('success', 'Sales invoice saved. Workflow sources were recalculated.')
            : redirect()->route('sales-invoices.show', $invoice)->with('success', 'Sales invoice created successfully.');
    }

    public function show(SalesInvoice $salesInvoice): View
    {
        $salesInvoice->load(['items.product', 'attachments', 'creator', 'reminders.creator']);
        if (Schema::hasColumn('sales_invoices', 'converted_invoice_id')) $salesInvoice->load('sourceInvoice');
        if (Schema::hasTable('sales_invoice_sends')) {
            $salesInvoice->load('sends.sender');
        }
        if (SalesInvoice::notesTableExists()) {
            $salesInvoice->load('adjustments.creator');
        }
        if (Schema::hasTable('cashflow_allocations')) {
            $salesInvoice->load('cashflowAllocations.cashflowEntry');
        }
        if (Schema::hasTable('sales_invoice_e_invoices')) {
            $salesInvoice->load('eInvoice');
        }
        if ($this->clientAvailable()) { $salesInvoice->load('client'); }
        if ($this->projectAvailable()) { $salesInvoice->load('project'); }

        /* `accounts` is not decoration: the record page carries the receipt
           dialog, and a dialog whose account list is missing is a 500. */
        /* The e-invoice card lives behind canRegister(), so a non-registered
           invoice never looks at $eInvoice at all — but the moment an IRN
           exists the card shows it, from this guarded hand-off (relation only
           ever loaded when the table exists — databases predating it must not
           touch it even here). */
        $loaded = $salesInvoice->relationLoaded('eInvoice') ? $salesInvoice->eInvoice : null;
        $eInvoice = $loaded;
        $eInvoiceIssues = $salesInvoice->invoice_type === 'tax'
            ? (new \App\Services\EInvoice\EInvoicePayload($salesInvoice))->issues()
            : null;

        return view('sales_invoices.show', [
            'invoice' => $salesInvoice,
            'accounts' => $this->accounts(),
            'receiptCategories' => $this->receiptCategories(),
            'reminderChannels' => SalesInvoiceReminder::channelOptions(),
            /* The e-invoice card's pre-flight list: the reasons registration
               would be refused, computed while the page renders so the card
               shows them instead of a dead "register" click. */
            'eInvoiceIssues' => $eInvoiceIssues,
            'eInvoice' => $eInvoice,
        ]);
    }

    public function edit(SalesInvoice $salesInvoice): View|RedirectResponse
    {
        $salesInvoice->load(['items', 'attachments']);
        return view('sales_invoices.form', array_merge($this->sharedData(), ['invoice' => $salesInvoice]));
    }

    public function update(Request $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        $data = $this->validatedData($request, $salesInvoice);
        $items = $data['items'] ?? [];
        $paymentRate = isset($data['payment_reassignment_rate']) ? (float) $data['payment_reassignment_rate'] : null;
        unset($data['items'], $data['attachments'], $data['payment_reassignment_rate']);
        $data = $this->prepareInvoiceData($request, $data);
        $sourceId = Schema::hasColumn('sales_invoices', 'converted_invoice_id')
            ? (int) ($salesInvoice->source_proforma_id ?: SalesInvoice::where('converted_invoice_id', $salesInvoice->id)->value('id')) : 0;
        $sourceProjectId = $sourceId ? (int) SalesInvoice::whereKey($sourceId)->value('project_id') : 0;

        DB::transaction(function () use ($request, $salesInvoice, $data, $items, $paymentRate, $sourceId, $sourceProjectId) {
            $expectedProjectId = (int) $salesInvoice->project_id;
            app(ProjectProducts::class)->prepareSalesChange([$expectedProjectId, $data['project_id'] ?? null, $sourceProjectId]);
            // The PI is the family mutex for conversion, edit and reversal.
            $source = $sourceId ? SalesInvoice::whereKey($sourceId)->lockForUpdate()->firstOrFail() : null;
            $requestedInvoice = $salesInvoice;
            $salesInvoice = SalesInvoice::whereKey($salesInvoice->id)->lockForUpdate()->firstOrFail();
            // A conversion may have happened after route binding. Never apply a
            // stale form to a different family without asking the office to reload.
            foreach (['converted_invoice_id', 'source_proforma_id', 'cash_converted_base_amount',
                'cash_converted_total_amount', 'tax_converted_base_amount', 'tax_converted_total_amount',
                'conversion_base_amount', 'conversion_total_amount', 'conversion_source_rate'] as $field) {
                if (Schema::hasColumn('sales_invoices', $field)
                    && (string) $requestedInvoice->getRawOriginal($field) !== (string) $salesInvoice->getRawOriginal($field)) {
                    throw ValidationException::withMessages(['invoice' => 'The conversion changed while this invoice was open. Reload before saving.']);
                }
            }
            if ((int) $salesInvoice->project_id !== $expectedProjectId) {
                throw ValidationException::withMessages(['project_id' => 'The invoice project changed. Reload before saving.']);
            }
            if ($source && ((int) $source->project_id !== $sourceProjectId || $source->invoice_type !== 'proforma'
                || ((int) $salesInvoice->source_proforma_id !== (int) $source->id && (int) $source->converted_invoice_id !== (int) $salesInvoice->id))) {
                throw ValidationException::withMessages(['invoice' => 'The conversion family changed. Reload before saving.']);
            }
            if (! $source && ((int) $salesInvoice->source_proforma_id > 0
                || (Schema::hasColumn('sales_invoices', 'converted_invoice_id') && SalesInvoice::where('converted_invoice_id', $salesInvoice->id)->exists()))) {
                throw ValidationException::withMessages(['invoice' => 'The conversion family changed. Reload before saving.']);
            }
            $previousProjectId = (int) $salesInvoice->project_id;
            $audit = app(SalesInvoiceChangeAudit::class);
            $before = $salesInvoice->status !== 'draft' || $data['status'] !== 'draft' ? $audit->snapshot($salesInvoice) : null;
            $eligible = $this->eligibleForAutoRounding($data['invoice_type'], $data['currency']);
            if (! $request->has('round_off')) {
                // A computed INR adjustment is not a manual foreign/cash one.
                $data['round_off'] = ! $eligible && $salesInvoice->auto_round_total ? 0 : $salesInvoice->round_off;
            }
            $auto = array_key_exists('auto_round_total', $data)
                ? (bool) $data['auto_round_total'] : (bool) $salesInvoice->auto_round_total;
            $data['auto_round_total'] = $eligible && $auto;
            // Do not merge today's organisation defaults over a registered
            // invoice when an API caller did not submit those seller fields.
            $adjustments = app(SalesInvoiceAdjustment::class);
            $registered = $adjustments->isLocked($salesInvoice);
            if ($registered) {
                foreach (array_keys(SalesInvoice::defaultSellerDetails()) as $field) {
                    if (! $request->exists($field)) $data[$field] = $salesInvoice->{$field};
                }
            }
            $adjustments->assertMoneyFieldsUnchanged($salesInvoice, $data, $items);
            $adjustments->invalidatePending($salesInvoice, $data, $items);
            $adjustments->prepareNotesForEdit($salesInvoice, $data, $paymentRate);
            app(SalesInvoicePaymentReassignment::class)->apply($salesInvoice, $data, $paymentRate);
            app(SalesInvoiceConversionEdit::class)->prepare($salesInvoice, $data, $paymentRate, $source);
            foreach (['sent_at', 'accepted_at', 'cancelled_at'] as $stamp) {
                if ($salesInvoice->{$stamp} && isset($data[$stamp])) $data[$stamp] = $salesInvoice->{$stamp};
            }
            $salesInvoice->update($data);
            if ($previousProjectId > 0 && $previousProjectId !== (int) $salesInvoice->project_id && Schema::hasTable('project_products')) {
                // A deliberately moved invoice may still post hidden product IDs
                // from its old project. Clear only those old-project links; the
                // new project can match unambiguously or surface them for review.
                $previousLinks = DB::table('project_products')->where('project_id', $previousProjectId)
                    ->whereIn('id', collect($items)->pluck('project_product_id')->filter()->all())
                    ->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
                foreach ($items as &$item) {
                    if (in_array((int) ($item['project_product_id'] ?? 0), $previousLinks, true)) $item['project_product_id'] = null;
                }
                unset($item);
            }
            if (! $registered) {
                $this->syncItemsAndTotals($salesInvoice, $items);
                app(SalesInvoiceConversionEdit::class)->assertSourceReconciles($salesInvoice->fresh());
            }
            if ($previousProjectId !== (int) $salesInvoice->project_id) {
                app(ProjectProducts::class)->refreshWorkflow($previousProjectId);
            }
            $this->storeAttachments($request, $salesInvoice);
            if ($before !== null) {
                $audit->record('sales-invoices.updated', $salesInvoice, ['before' => $before, 'after' => $audit->snapshot($salesInvoice->fresh())]);
            }
        });

        return redirect()->route('sales-invoices.show', $salesInvoice)->with('success', 'Sales invoice updated successfully.');
    }

    public function destroy(SalesInvoice $salesInvoice): RedirectResponse
    {
        if ($salesInvoice->isConvertedCash()) {
            $pi = app(CashInvoiceDeletion::class)->delete($salesInvoice);

            return redirect()->route('sales-invoices.show', $pi)->with('success',
                'Cash Invoice deleted and conversion reversed. Its value and all linked receipts are back on '.$pi->invoice_number.'. Bank balances are unchanged.');
        }
        if ($salesInvoice->invoice_type === 'tax' && Schema::hasColumn('sales_invoices', 'converted_invoice_id')) {
            $sourceId = (int) ($salesInvoice->source_proforma_id ?: SalesInvoice::where('converted_invoice_id', $salesInvoice->id)->value('id'));
            if ($sourceId) {
                $pi = app(TaxInvoiceConversionDeletion::class)->delete($salesInvoice, $sourceId);
                return redirect()->route('sales-invoices.show', $pi)->with('success',
                    'Tax conversion reversed. Its value and receipts returned to '.$pi->invoice_number.'; bank balances are unchanged.');
            }
        }
        app(SalesInvoiceAdjustment::class)->assertDeletable($salesInvoice);
        DB::transaction(function () use ($salesInvoice) {
            $expectedProjectId = (int) $salesInvoice->project_id;
            app(ProjectProducts::class)->prepareSalesChange([$expectedProjectId]);
            $salesInvoice = SalesInvoice::whereKey($salesInvoice->id)->lockForUpdate()->firstOrFail();
            if ((int) $salesInvoice->project_id !== $expectedProjectId) {
                throw ValidationException::withMessages(['invoice' => 'The invoice project changed. Reload before deleting.']);
            }
            app(SalesInvoiceAdjustment::class)->assertDeletable($salesInvoice);
            $previousProjectId = (int) $salesInvoice->project_id;
            $audit = app(SalesInvoiceChangeAudit::class);
            $snapshot = $audit->snapshot($salesInvoice);
            if ($salesInvoice->invoice_type === 'proforma' && Schema::hasColumn('sales_invoices', 'source_proforma_id')) {
                $children = SalesInvoice::where('source_proforma_id', $salesInvoice->id)->orderBy('id')->lockForUpdate()->get();
                if ($salesInvoice->converted_invoice_id && ! $children->contains('id', $salesInvoice->converted_invoice_id)) {
                    $forward = SalesInvoice::whereKey($salesInvoice->converted_invoice_id)->lockForUpdate()->first();
                    if ($forward) $children->push($forward);
                }
                $snapshot['conversion_children'] = $children->map(fn ($child) => $child->only([
                    'id', 'invoice_number', 'invoice_type', 'source_proforma_id', 'conversion_base_amount', 'conversion_total_amount', 'conversion_source_rate',
                ]))->all();
                foreach ($children as $child) {
                    $child->source_proforma_id = null;
                    $child->conversion_base_amount = 0;
                    $child->conversion_total_amount = 0;
                    if (Schema::hasColumn('sales_invoices', 'conversion_source_rate')) $child->conversion_source_rate = null;
                    if (! $child->save()) throw new \RuntimeException('Conversion unlink failed.');
                }
            }
            $snapshot['payment_reversals'] = app(SalesInvoicePaymentReversal::class)->reverse($salesInvoice);
            $links = app(SalesInvoiceDependentLinks::class);
            $snapshot['dependent_links'] = $links->detach($salesInvoice);
            if ($salesInvoice->status !== 'draft' || $salesInvoice->sent_at || $snapshot['payment_reversals']
                || $snapshot['notes'] || $snapshot['sends'] || $snapshot['reminders'] || $snapshot['attachments'] || $snapshot['e_invoice']
                || ! empty($snapshot['conversion_children']) || collect($snapshot['dependent_links'])->contains(fn ($rows) => ! empty($rows))) {
                $audit->record('sales-invoices.deleted', $salesInvoice, $snapshot);
            }
            // Attachment bytes are retained as audit evidence; their metadata
            // remains in the snapshot even after their database rows cascade.
            if (! $salesInvoice->delete()) {
                throw ValidationException::withMessages(['invoice' => 'The invoice could not be deleted. No reversal was saved.']);
            }
            $links->refresh($snapshot['dependent_links'], $previousProjectId);
        });

        return redirect()->route('sales-invoices.index')->with('success', 'Sales invoice deleted. Any linked payment offsets are ERP adjustments, not bank refunds.');
    }

    public function print(SalesInvoice $salesInvoice): View
    {
        $loads = ['items', 'attachments'];
        if (Schema::hasTable('sales_invoice_e_invoices')) {
            $loads[] = 'eInvoice';
        }
        $salesInvoice->load($loads);
        return view('sales_invoices.print', [
            'invoice' => $salesInvoice,
            'publicMode' => false,
            'eInvoice' => $salesInvoice->relationLoaded('eInvoice') ? $salesInvoice->eInvoice : null,
        ]);
    }

    public function publicShow(string $token): View
    {
        $invoice = SalesInvoice::where('public_token', $token)
            ->where('show_client_portal', true)
            ->where('status', '!=', 'draft')
            ->with(array_merge(['items', 'publicAttachments'],
                Schema::hasTable('sales_invoice_e_invoices') ? ['eInvoice'] : []))
            ->firstOrFail();
        return view('sales_invoices.print', [
            'invoice' => $invoice,
            'publicMode' => true,
            'eInvoice' => $invoice->relationLoaded('eInvoice') ? $invoice->eInvoice : null,
        ]);
    }

    public function markSent(SalesInvoice $salesInvoice): RedirectResponse
    {
        DB::transaction(function () use ($salesInvoice) {
            $expectedProjectId = (int) $salesInvoice->project_id;
            app(ProjectProducts::class)->prepareSalesChange([$expectedProjectId]);
            $invoice = SalesInvoice::whereKey($salesInvoice->id)->lockForUpdate()->firstOrFail();
            if ((int) $invoice->project_id !== $expectedProjectId) {
                throw ValidationException::withMessages(['invoice' => 'The invoice project changed. Reload before marking it sent.']);
            }
            $invoice->update(['status' => 'sent', 'sent_at' => now(), 'show_client_portal' => true]);
            app(ProjectProducts::class)->refreshWorkflow($expectedProjectId);
        });
        return back()->with('success', 'Invoice marked as sent and visible to client portal.');
    }

    public function emailClient(Request $request, SalesInvoice $salesInvoice, OfficeBriefing $briefing): RedirectResponse
    {
        if ($salesInvoice->status === 'cancelled') {
            return back()->with('error', 'A cancelled invoice is never emailed to the client.');
        }

        $data = $request->validate([
            'to' => ['required', 'string', 'max:500'],
            'cc' => ['nullable', 'string', 'max:500'],
            'subject' => ['required', 'string', 'max:190'],
            'message' => ['required', 'string', 'max:4000'],
            'mark_sent' => ['nullable', 'boolean'],
        ]);

        /* comma/semicolon lists, like the contacts card already teaches people */
        [$to, $badTo] = $this->splitEmails($data['to']);
        [$cc, $badCc] = $this->splitEmails((string) ($data['cc'] ?? ''));
        if (! $to || $badTo) {
            throw ValidationException::withMessages(['to' => $badTo
                ? 'Not an e-mail address: '.implode(', ', $badTo)
                : 'Who does this go to?']);
        }
        if ($badCc) {
            throw ValidationException::withMessages(['cc' => 'Not an e-mail address: '.implode(', ', $badCc)]);
        }

        if (! config('mail.from.address')) {
            return back()->with('error', 'No sender address is configured — set one in Organisation settings before the office can email invoices.');
        }

        /* An unticked box in the form is an *absent* key, so no default-true:
           the checkbox's own @checked default is what makes "mark sent" the
           usual path. */
        $markSent = $request->boolean('mark_sent');
        $mail = new SalesInvoiceMail($salesInvoice, $data['subject'], $data['message'],
            $markSent || (bool) $salesInvoice->show_client_portal);

        // Reserve an honest audit entry before the external side effect. If this
        // insert fails, no mail is attempted; if recording the result fails
        // afterwards, the remaining pending row warns that delivery is unknown.
        $send = SalesInvoiceSend::create([
            'sales_invoice_id' => $salesInvoice->id,
            'channel' => 'email',
            'recipients' => implode(', ', $to),
            'cc' => $cc ? implode(', ', $cc) : null,
            'subject' => $data['subject'],
            'message' => $data['message'],
            'status' => SalesInvoiceSend::STATUS_PENDING,
            'sent_by' => Auth::id(),
            'sent_at' => now(),
        ]);
        $error = null;
        try {
            $pending = Mail::to($to);
            if ($cc) {
                $pending->cc($cc);
            }
            $pending->send($mail);
        } catch (\Throwable $e) {
            // Bound the provider's message before it enters the alert and flash
            // text as well as the audit log; a very long error must not cause
            // a second database failure after the external delivery attempt.
            $error = Str::limit($e->getMessage(), 500, '');
        }

        $send->update([
            'status' => $error === null ? SalesInvoiceSend::STATUS_SENT : SalesInvoiceSend::STATUS_FAILED,
            'error' => $error === null ? null : Str::limit($error, 500, ''),
        ]);

        if ($error !== null) {
            $briefing->workflowNotice([
                'event_key' => 'invoice.email_failed',
                'fingerprint' => 'invoice.email_failed:'.$salesInvoice->id,
                'title' => 'Invoice '.$salesInvoice->invoice_number.' delivery is unconfirmed',
                'body' => 'The mailer reported an error for '.implode(', ', $to).': '.$error.'. Check delivery before retrying.',
                'severity' => 'attention',
                'requires_ack' => true,
                'team' => 'accounts',
                'action_url' => route('sales-invoices.show', $salesInvoice),
                'action_label' => 'Open the invoice',
            ]);

            return back()->with('error', 'The mailer reported an error ('.$error.'). Delivery is unconfirmed; check before retrying. The attempt is logged on the invoice.');
        }

        if ($markSent) {
            $updates = ['sent_at' => now(), 'show_client_portal' => true];
            if ($salesInvoice->status === 'draft') {
                $updates['status'] = 'sent';
            }
            $salesInvoice->update($updates);
        }

        return back()->with('success', 'Emailed '.$salesInvoice->invoice_number
            .' to '.implode(', ', $to).'. It is on the invoice\'s send log.');
    }

    private function splitEmails(string $line): array
    {
        $parts = array_values(array_filter(preg_split('/[\s,;]+/', trim($line))));
        $bad = array_values(array_filter($parts, fn ($p) => ! filter_var($p, FILTER_VALIDATE_EMAIL)));

        return [$bad ? [] : $parts, $bad];
    }

    public function destroyAttachment(SalesInvoiceAttachment $attachment): RedirectResponse
    {
        if ($attachment->file_path) {
            Storage::disk('public')->delete($attachment->file_path);
        }
        $attachment->delete();

        return back()->with('success', 'Attachment deleted successfully.');
    }

    private function validatedData(Request $request, ?SalesInvoice $invoice = null): array
    {
        if ($request->input('invoice_type') === 'cash') $request->merge(['gst_type' => 'none']);
        return $request->validate([
            'invoice_number' => ['bail', 'nullable', 'string', 'max:255', 'unique:sales_invoices,invoice_number,'.($invoice ? $invoice->id : 'NULL'),
                function ($attribute, $value, $fail) {
                    if (CashInvoiceDeletion::numberWasReversed($value)) {
                        $fail('This invoice number is reserved in the cash reversal audit history. Leave it blank to generate a new number.');
                    }
                },
            ],
            'invoice_type' => ['required', 'in:proforma,tax,cash'],
            'status' => ['required', Rule::in(array_keys(SalesInvoice::statusOptions()))],
            'client_id' => ['nullable', 'integer'],
            'project_id' => ['nullable', 'integer'],
            'invoice_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'valid_until' => ['nullable', 'date'],
            'currency' => ['required', 'in:INR,USD,RMB'],
            'exchange_rate' => ['nullable', 'numeric', 'min:0'],
            'payment_reassignment_rate' => ['nullable', 'numeric', 'gt:0', 'decimal:0,9'],
            'gst_type' => ['required', Rule::in($request->input('invoice_type') === 'cash' ? ['none'] : ['intra_state', 'inter_state', 'export'])],
            'place_of_supply' => ['nullable', 'string', 'max:255'],
            'po_number' => ['nullable', 'string', 'max:255'],
            'po_date' => ['nullable', 'date'],

            'seller_company_name' => ['nullable', 'string', 'max:255'],
            'seller_address' => ['nullable', 'string'],
            'seller_city' => ['nullable', 'string', 'max:255'],
            'seller_state' => ['nullable', 'string', 'max:255'],
            'seller_country' => ['nullable', 'string', 'max:255'],
            'seller_pincode' => ['nullable', 'string', 'max:30'],
            /* Cash invoices carry no GST fields (the writer nulls them), so
               checksum-gate them only on the invoice types where GST is live. */
            'seller_gstin' => array_filter(['nullable', 'string', 'max:30',
                $request->input('invoice_type') === 'cash' ? null : new ValidGstin]),
            'seller_pan' => ['nullable', 'string', 'max:20'],
            'seller_email' => ['nullable', 'string', 'max:255'],
            'seller_mobile' => ['nullable', 'string', 'max:40'],
            'seller_website' => ['nullable', 'string', 'max:255'],
            'seller_bank_name' => ['nullable', 'string', 'max:255'],
            'seller_account_holder' => ['nullable', 'string', 'max:255'],
            'seller_account_number' => ['nullable', 'string', 'max:255'],
            'seller_ifsc' => ['nullable', 'string', 'max:255'],
            'seller_branch' => ['nullable', 'string', 'max:255'],
            'seller_swift' => ['nullable', 'string', 'max:255'],

            'client_company_name' => ['nullable', 'string', 'max:255'],
            'client_brand_name' => ['nullable', 'string', 'max:255'],
            'client_contact_name' => ['nullable', 'string', 'max:255'],
            'client_email' => ['nullable', 'string', 'max:255'],
            'client_mobile' => ['nullable', 'string', 'max:40'],
            'client_gstin' => array_filter(['nullable', 'string', 'max:30',
                $request->input('invoice_type') === 'cash' ? null : new ValidGstin]),
            'client_pan' => ['nullable', 'string', 'max:20'],
            'billing_address' => ['nullable', 'string'],
            'billing_city' => ['nullable', 'string', 'max:255'],
            'billing_state' => ['nullable', 'string', 'max:255'],
            'billing_country' => ['nullable', 'string', 'max:255'],
            'billing_pincode' => ['nullable', 'string', 'max:30'],
            'shipping_address' => ['nullable', 'string'],
            'shipping_city' => ['nullable', 'string', 'max:255'],
            'shipping_state' => ['nullable', 'string', 'max:255'],
            'shipping_country' => ['nullable', 'string', 'max:255'],
            'shipping_pincode' => ['nullable', 'string', 'max:30'],

            'payment_terms' => ['nullable', 'string', 'max:255'],
            'advance_required' => ['nullable', 'boolean'],
            'advance_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'balance_before_dispatch' => ['nullable', 'boolean'],
            'payment_tolerance' => ['nullable', 'numeric', 'min:0'],
            'delivery_terms' => ['nullable', 'string', 'max:255'],
            'dispatch_terms' => ['nullable', 'string', 'max:255'],
            'transport_mode' => ['nullable', 'string', 'max:255'],
            'sales_person' => ['nullable', 'string', 'max:255'],
            'discount_type' => ['nullable', 'in:amount,percent'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'freight_amount' => ['nullable', 'numeric', 'min:0'],
            'packing_amount' => ['nullable', 'numeric', 'min:0'],
            'other_charges' => ['nullable', 'numeric', 'min:0'],
            'round_off' => ['nullable', 'numeric', $request->input('invoice_type') === 'tax' ? 'decimal:0,2' : 'decimal:0,3'],
            'auto_round_total' => ['sometimes', 'boolean'],
            'amount_paid' => ['nullable', 'numeric', 'decimal:0,3', 'min:0'],
            'terms_conditions' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'show_client_portal' => ['nullable', 'boolean'],

            'items' => ['nullable', 'array'],
            'items.*.id' => ['nullable', 'integer', 'distinct'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.project_product_id' => ['nullable', 'integer'],
            'items.*.product_name' => ['nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.hsn_sac' => ['nullable', 'string', 'max:30'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.unit_price' => ['nullable', 'numeric', 'decimal:0,3', 'min:0'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0'],
            'items.*.gst_percent' => ['nullable', 'numeric', 'min:0'],
            'items.*.remarks' => ['nullable', 'string'],
            'attachments.*' => ['nullable', 'file', 'max:20480'],
        ]);
    }

    private function prepareInvoiceData(Request $request, array $data): array
    {
        $data = array_merge(SalesInvoice::defaultSellerDetails(), $data);
        $data['discount_type'] = $data['discount_type'] ?? 'amount';
        $data['discount_value'] = $data['discount_value'] ?? 0;
        $data['freight_amount'] = $data['freight_amount'] ?? 0;
        $data['packing_amount'] = $data['packing_amount'] ?? 0;
        $data['other_charges'] = $data['other_charges'] ?? 0;
        $data['round_off'] = $data['round_off'] ?? 0;
        $data['amount_paid'] = $data['amount_paid'] ?? 0;
        $data['terms_conditions'] = ($data['terms_conditions'] ?? null) ?: SalesInvoice::defaultTerms($data['invoice_type'] === 'cash');
        $data['show_client_portal'] = $request->boolean('show_client_portal');
        $data['advance_required'] = $request->boolean('advance_required');
        $data['balance_before_dispatch'] = $request->boolean('balance_before_dispatch');
        $data['advance_percentage'] = $data['advance_required'] ? ($data['advance_percentage'] ?? 0) : null;
        $data['payment_tolerance'] = $data['payment_tolerance'] ?? 0;

        if (! empty($data['client_id'])) {
            $client = $this->clientById($data['client_id']);
            if ($client) {
                $data = array_merge($data, array_filter($this->clientSnapshot($client), function ($value) {
                    return $value !== null && $value !== '';
                }));
            }
        }

        if ($data['status'] === 'sent' && empty($data['sent_at'])) {
            $data['sent_at'] = now();
        }
        if ($data['status'] === 'accepted' && empty($data['accepted_at'])) {
            $data['accepted_at'] = now();
        }
        if ($data['status'] === 'cancelled' && empty($data['cancelled_at'])) {
            $data['cancelled_at'] = now();
        }

        if ($data['invoice_type'] === 'cash') {
            foreach (['seller_gstin', 'client_gstin', 'seller_pan', 'client_pan', 'place_of_supply'] as $field) $data[$field] = null;
            $data['gst_type'] = 'none';
        }
        return $data;
    }

    private function eligibleForAutoRounding(string $type, string $currency): bool
    {
        return $currency === 'INR' && in_array($type, ['proforma', 'tax'], true);
    }

    private function rupeeRoundOff(float $amount, int $precision): float
    {
        // The document is calculated at its own precision before whole-INR
        // rounding. Its signed adjustment is stored at that same precision.
        $amount = round($amount, $precision);

        return round(round($amount, 0, PHP_ROUND_HALF_UP) - $amount, $precision);
    }

    private function syncItemsAndTotals(SalesInvoice $invoice, array $items): void
    {
        $precision = $invoice->invoice_type === 'tax' ? 2 : 3;
        $existing = $invoice->items()->lockForUpdate()->get()->keyBy('id');
        $kept = [];
        $returned = Schema::hasTable('sales_invoice_notes')
            ? $invoice->adjustments()->where('is_return', true)->where('status', 'issued')->get()
                ->flatMap(fn ($note) => collect($note->lines ?? []))->groupBy('item_id')
                ->map(fn ($lines) => (float) $lines->sum('quantity'))
            : collect();

        $subtotal = 0;
        $taxableTotal = 0;
        $cgstTotal = 0;
        $sgstTotal = 0;
        $igstTotal = 0;
        $sort = 1;

        foreach ($items as $item) {
            if (blank($item['product_name'] ?? null) && blank($item['product_id'] ?? null)) {
                continue;
            }

            $productName = $item['product_name'] ?: $this->productName($item['product_id'] ?? null);
            $qty = (float) ($item['quantity'] ?? 1);
            $unitPrice = (float) ($item['unit_price'] ?? 0);
            $gross = round($qty * $unitPrice, $precision);
            $discountPercent = (float) ($item['discount_percent'] ?? 0);
            $discountAmount = round($gross * ($discountPercent / 100), $precision);
            $taxable = max($gross - $discountAmount, 0);
            $gstPercent = $invoice->isCash() ? 0 : (float) ($item['gst_percent'] ?? 18);
            $cgst = 0;
            $sgst = 0;
            $igst = 0;

            if ($invoice->gst_type === 'inter_state') {
                $igst = round($taxable * ($gstPercent / 100), $precision);
            } elseif ($invoice->gst_type === 'intra_state') {
                $cgst = round($taxable * (($gstPercent / 2) / 100), $precision);
                $sgst = round($taxable * (($gstPercent / 2) / 100), $precision);
            }

            $lineTotal = round($taxable + $cgst + $sgst + $igst, $precision);

            $id = (int) ($item['id'] ?? 0);
            if ($id && (! $existing->has($id) || isset($kept[$id]))) {
                throw ValidationException::withMessages(['items' => 'An invoice line is duplicated or does not belong to this invoice. Reload and try again.']);
            }
            if ($id && $qty + 0.0001 < (float) ($returned[$id] ?? 0)) {
                throw ValidationException::withMessages(['items' => 'A line quantity cannot be less than the quantity already returned. Review the return first.']);
            }
            $attributes = [
                'product_id' => $item['product_id'] ?? null,
                'project_product_id' => $item['project_product_id'] ?? null,
                'product_name' => $productName ?: 'Product',
                'description' => $item['description'] ?? null,
                'hsn_sac' => $invoice->isCash() ? null : ($item['hsn_sac'] ?? null),
                'quantity' => $qty ?: 1,
                'unit' => $item['unit'] ?? 'pcs',
                'unit_price' => $unitPrice,
                'gross_amount' => $gross,
                'discount_percent' => $discountPercent,
                'discount_amount' => $discountAmount,
                'taxable_amount' => $taxable,
                'gst_percent' => $gstPercent,
                'cgst_amount' => $cgst,
                'sgst_amount' => $sgst,
                'igst_amount' => $igst,
                'line_total' => $lineTotal,
                'sort_order' => $sort,
                'remarks' => $item['remarks'] ?? null,
            ];
            if ($id) {
                $existing[$id]->update($attributes);
                $kept[$id] = true;
            } else {
                $invoice->items()->create($attributes);
            }

            $subtotal += $gross;
            $taxableTotal += $taxable;
            $cgstTotal += $cgst;
            $sgstTotal += $sgst;
            $igstTotal += $igst;
            $sort++;
        }

        foreach ($existing as $id => $line) {
            if (isset($kept[$id])) continue;
            if ((float) ($returned[$id] ?? 0) > 0) {
                throw ValidationException::withMessages(['items' => 'A line with an issued return must remain on the invoice. Review the return before removing the line.']);
            }
            // Keep the physical packing evidence when its source line is
            // removed; never leave a polymorphic pointer to a deleted line.
            if (Schema::hasTable('packaging_list_items') && Schema::hasColumn('packaging_list_items', 'source_item_id')) {
                DB::table('packaging_list_items')->where('source_type', 'sales_invoice')->where('source_item_id', $id)
                    ->update(['source_type' => null, 'source_item_id' => null]);
            }
            if (! $line->delete()) throw new \RuntimeException('Invoice line removal failed.');
        }
        $invoice->unsetRelation('items');

        $invoiceDiscountValue = (float) ($invoice->discount_value ?? 0);
        $invoiceDiscount = $invoice->discount_type === 'percent'
            ? round($taxableTotal * ($invoiceDiscountValue / 100), $precision)
            : min($invoiceDiscountValue, $taxableTotal);

        $taxableAfterInvoiceDiscount = max($taxableTotal - $invoiceDiscount, 0);
        $taxAdjustmentRatio = $taxableTotal > 0 ? ($taxableAfterInvoiceDiscount / $taxableTotal) : 1;
        $cgstTotal = round($cgstTotal * $taxAdjustmentRatio, $precision);
        $sgstTotal = round($sgstTotal * $taxAdjustmentRatio, $precision);
        $igstTotal = round($igstTotal * $taxAdjustmentRatio, $precision);

        $charges = (float) $invoice->freight_amount + (float) $invoice->packing_amount + (float) $invoice->other_charges;
        $beforeRoundOff = round($taxableAfterInvoiceDiscount + $cgstTotal + $sgstTotal + $igstTotal + $charges, $precision);
        $roundOff = $invoice->auto_round_total && $this->eligibleForAutoRounding($invoice->invoice_type, $invoice->currency)
            ? $this->rupeeRoundOff($beforeRoundOff, $precision) : (float) $invoice->round_off;
        $total = round($beforeRoundOff + $roundOff, $precision);
        /* The balance is the money rule's: what the invoice says was received
           before it was recorded in the ledger, plus every receipt filed against
           it. `PartyStatement` prints this column on a client's statement, so it
           has to agree with the list the client is chased from. */
        $balance = round(max($total - (float) $invoice->cash_converted_total_amount - (float) $invoice->tax_converted_total_amount
            - $invoice->creditedTotal() + $invoice->debitedTotal()
            - round((float) $invoice->amount_paid + $invoice->ledgerReceived(), 3), 0), 3);

        $invoice->update([
            'subtotal' => round($subtotal, $precision),
            'discount_amount' => round($invoiceDiscount, $precision),
            'taxable_amount' => round($taxableAfterInvoiceDiscount, $precision),
            'cgst_amount' => $cgstTotal,
            'sgst_amount' => $sgstTotal,
            'igst_amount' => $igstTotal,
            'round_off' => $roundOff,
            'total_amount' => $total,
            'balance_amount' => $balance,
            'amount_in_words' => $this->amountInWords($total, $invoice->currency),
        ]);

        /* The lines are the client's own facts, so they are what the project is
           making: the products tab reads them from here rather than from a
           second entry the office has to keep in step. A row the office edits
           later is updated, never duplicated — the service matches the line to
           its product row before it writes. */
        if ($invoice->isConvertedCash()) {
            // A financial cash-conversion line is not a manufactured product.
            app(ProjectProducts::class)->refreshWorkflow((int) $invoice->project_id);
        } else {
            app(ProjectProducts::class)->fromSalesInvoice($invoice);
        }
    }

    private function storeAttachments(Request $request, SalesInvoice $invoice): void
    {
        foreach ((array) $request->file('attachments', []) as $file) {
            if (! $file) {
                continue;
            }
            $extension = strtolower((string) $file->getClientOriginalExtension());
            $path = $file->store('sales-invoices/'.$invoice->id, 'public');
            $invoice->attachments()->create([
                'title' => $file->getClientOriginalName(),
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'file_size' => $file->getSize(),
                'extension' => $extension,
                'is_public' => true,
                'uploaded_by' => Auth::id(),
            ]);
        }
    }

    private function clientSnapshots($clients): array
    {
        return $clients->mapWithKeys(fn ($client) => [
            $client->id => array_filter($this->clientSnapshot($client), fn ($value) => filled($value)),
        ])->all();
    }

    /* The invoice's own copy of the client. Every field here is a value the
       printed invoice shows, so every field here has an input on the form: a
       value the office cannot see is a value it cannot correct before it prints. */
    private function clientSnapshot($client): array
    {
        return ClientInvoiceSnapshot::from($client);
    }

    private function itemsFromSource($project = null): array
    {
        $items = [];

        if ($project && method_exists($project, 'products')) {
            $project->load('products');
            foreach ($project->products as $row) {
                $items[] = [
                    'project_product_id' => $row->id,
                    'product_id' => $row->product_id,
                    'product_name' => $row->product_name,
                    'description' => $row->notes,
                    'quantity' => $row->quantity ?: 1,
                    'unit' => $row->unit ?: 'pcs',
                    'unit_price' => $row->unit_price ?: 0,
                    'gst_percent' => 18,
                    'discount_percent' => 0,
                ];
            }
        }

        if (! $items) {
            $items[] = ['product_name' => '', 'quantity' => 1, 'unit' => 'pcs', 'unit_price' => 0, 'gst_percent' => 18, 'discount_percent' => 0];
        }

        return $items;
    }

    private function productName($productId): ?string
    {
        if (! $productId || ! $this->productAvailable()) {
            return null;
        }

        $product = \App\Models\Product::find($productId);
        return $product ? $product->name : null;
    }

    private function makeInvoiceNumber(string $type): string
    {
        $financialYear = now()->month >= 4
            ? now()->format('y') . '-' . now()->addYear()->format('y')
            : now()->subYear()->format('y') . '-' . now()->format('y');
            
        $prefix = match ($type) { 'tax' => "MP/INV/{$financialYear}/", 'cash' => "MP/CI/{$financialYear}/", default => "MP/PI/{$financialYear}/" };
        $next = str_pad((string) (SalesInvoice::where('invoice_type', $type)->whereYear('created_at', now()->year)->count() + 1), 3, '0', STR_PAD_LEFT);
        
        $lastInvoice = SalesInvoice::where('invoice_type', $type)
            ->whereYear('created_at', now()->year)
            ->latest('id')
            ->value('invoice_number');
        
        $lastNumber = $lastInvoice ? (int) last(explode('/', $lastInvoice)) : 0;
        $next = str_pad((string) ($lastNumber + 1), 3, '0', STR_PAD_LEFT);
        
        $number = $prefix.$next;

        while (SalesInvoice::where('invoice_number', $number)->exists()
            || ($type === 'cash' && CashInvoiceDeletion::numberWasReversed($number))) {
            $next = str_pad((string) ((int) $next + 1), 3, '0', STR_PAD_LEFT);
            $number = $prefix.$next;
        }

        return $number;
    }

    private function amountInWords(float $amount, string $currency): string
    {
        $thousandths = (int) round($amount * 1000);
        $number = intdiv($thousandths, 1000);
        $paise = intdiv($thousandths % 1000, 10);
        $tenthOfPaise = $thousandths % 10;

        $words = $this->numberToWords($number);
        $currencyLabel = $currency === 'INR' ? 'Rupees' : $currency;

        $text = $currencyLabel.' '.$words;
        if ($paise > 0) {
            $text .= ' and '.$this->numberToWords($paise).' Paise';
        }
        if ($tenthOfPaise > 0) {
            $text .= ' and '.$this->numberToWords($tenthOfPaise).' '.($tenthOfPaise === 1 ? 'Tenth' : 'Tenths').' of a Paise';
        }

        return $text.' Only';
    }

    private function numberToWords(int $number): string
    {
        if ($number === 0) {
            return 'Zero';
        }

        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
            'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        $convertBelowHundred = function ($n) use ($ones, $tens) {
            if ($n < 20) {
                return $ones[$n];
            }
            return trim($tens[(int) floor($n / 10)].' '.$ones[$n % 10]);
        };

        $convertBelowThousand = function ($n) use ($ones, $convertBelowHundred) {
            $words = '';
            if ($n >= 100) {
                $words .= $ones[(int) floor($n / 100)].' Hundred ';
                $n = $n % 100;
            }
            if ($n > 0) {
                $words .= $convertBelowHundred($n);
            }
            return trim($words);
        };

        $parts = [];
        $crore = (int) floor($number / 10000000);
        if ($crore) {
            $parts[] = $convertBelowThousand($crore).' Crore';
            $number %= 10000000;
        }
        $lakh = (int) floor($number / 100000);
        if ($lakh) {
            $parts[] = $convertBelowThousand($lakh).' Lakh';
            $number %= 100000;
        }
        $thousand = (int) floor($number / 1000);
        if ($thousand) {
            $parts[] = $convertBelowThousand($thousand).' Thousand';
            $number %= 1000;
        }
        if ($number) {
            $parts[] = $convertBelowThousand($number);
        }

        return implode(' ', array_filter($parts));
    }


    /**
     * Record a chase.
     *
     * The office rings, WhatsApps and emails all month; this is where that gets
     * written down — which invoice, which channel, which day, what was said and
     * what came back. The list reads "last nudged" from these rows, so a chase
     * nobody logged is a client who will be rung twice.
     */
    public function logReminder(Request $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        $data = $request->validate([
            'channel' => ['nullable', Rule::in(array_keys(SalesInvoiceReminder::channelOptions()))],
            'reminded_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:4000'],
        ]);

        $reminder = new SalesInvoiceReminder();
        $reminder->sales_invoice_id = $salesInvoice->id;
        $reminder->channel = $data['channel'] ?? 'whatsapp';
        $reminder->reminded_at = $data['reminded_at'] ?? now()->toDateString();
        // what was sent, unless the office says it sent something else
        $reminder->message = $data['message'] ?? $salesInvoice->reminderMessage();
        $reminder->note = $data['note'] ?? null;
        $reminder->created_by = Auth::id();
        $reminder->save();

        return back()->with('success', 'Reminder logged against '.$salesInvoice->invoice_number
            .' ('.$reminder->channelLabel().'). '.$salesInvoice->reminderCount().' in total.');
    }

    /**
     * One action, many rows — the month-end sweep.
     *
     * Each action is the same change the row menu makes, applied in a loop: there
     * is no second implementation of "mark sent" here. `delete_drafts` refuses
     * anything that has left draft, because a sent invoice is a document the
     * client already holds.
     */
    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(self::BULK_ACTIONS))],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'channel' => ['nullable', Rule::in(array_keys(SalesInvoiceReminder::channelOptions()))],
        ]);

        $invoices = SalesInvoice::query()->whereIn('id', $data['ids'])->get();
        $done = 0;
        $skipped = 0;

        DB::transaction(function () use ($data, $invoices, &$done, &$skipped) {
            $expectedProjects = $invoices->mapWithKeys(fn ($invoice) => [$invoice->id => (int) $invoice->project_id]);
            $changedProjects = [];
            if ($data['action'] === 'delete_drafts') app(ProjectProducts::class)->prepareSalesChange($expectedProjects->values()->all());
            foreach ($invoices as $invoice) {
                $invoice = SalesInvoice::whereKey($invoice->id)->lockForUpdate()->first();
                if (! $invoice) { $skipped++; continue; }
                if ($data['action'] === 'delete_drafts' && (int) $invoice->project_id !== $expectedProjects[$invoice->id]) { $skipped++; continue; }
                switch ($data['action']) {
                    case 'mark_sent':
                        /* a cancelled document was withdrawn on purpose: it is not
                           dragged back to sent by a sweep of the page */
                        if ($invoice->status === 'cancelled') {
                            $skipped++;
                            break;
                        }

                        $invoice->update(['status' => 'sent', 'sent_at' => now(), 'show_client_portal' => true]);
                        $done++;
                        break;

                    case 'portal_on':
                    case 'portal_off':
                        $invoice->update(['show_client_portal' => $data['action'] === 'portal_on']);
                        $done++;
                        break;

                    case 'remind':
                        $reminder = new SalesInvoiceReminder();
                        $reminder->sales_invoice_id = $invoice->id;
                        $reminder->channel = $data['channel'] ?? 'whatsapp';
                        $reminder->reminded_at = now()->toDateString();
                        $reminder->message = $invoice->reminderMessage();
                        $reminder->created_by = Auth::id();
                        $reminder->save();
                        $done++;
                        break;

                    case 'delete_drafts':
                        // only what never left the desk
                        if ($invoice->status === 'draft' && ! $invoice->hasMonetaryConversions()) {
                            $changedProjects[] = (int) $invoice->project_id;
                            $invoice->delete();
                            $done++;
                        } else {
                            $skipped++;
                        }
                        break;
                }
            }
            foreach (array_unique($changedProjects) as $projectId) app(ProjectProducts::class)->refreshWorkflow($projectId);
        });

        $message = $done.' '.Str::plural('invoice', $done).' — '
            .mb_strtolower(self::BULK_ACTIONS[$data['action']]).' done.';

        if ($skipped) {
            $why = $data['action'] === 'delete_drafts'
                ? 'left alone — not an unlinked draft; linked Cash Invoices need individual deletion to reverse their conversion safely'
                : 'left alone — cancelled';

            $message .= ' '.$skipped.' '.Str::plural('invoice', $skipped).' '.$why.'.';
        }

        return back()->with('success', $message);
    }

    /**
     * The file the CA asks for: HSN and rate-wise, for the period on screen.
     *
     * Drafts and cancellations are left out on purpose — they are not tax
     * documents, and a summary that counted them would state a GST liability the
     * office never incurred. The rows come from the invoice **items**, which is
     * where HSN and rate actually live; the invoice header only carries the
     * totals.
     */
    public function gstExport(Request $request): StreamedResponse
    {
        $filters = app(SalesInvoiceFilters::class)->fromRequest($request);
        $selected = $this->selectedIds($request);

        $invoices = $this->filteredQuery($filters)
            ->whereNotIn('sales_invoices.status', ['draft', 'cancelled'])->where('sales_invoices.invoice_type', '!=', 'cash');

        if ($selected !== []) {
            $invoices->whereIn('sales_invoices.id', $selected);
        }

        $rows = SalesInvoiceItem::query()
            ->whereIn('sales_invoice_id', (clone $invoices)->reorder()->select('sales_invoices.id'))
            ->selectRaw('coalesce(hsn_sac, "") as hsn_sac, gst_percent, count(distinct sales_invoice_id) as invoices'
                .', sum(quantity) as quantity, sum(taxable_amount) as taxable, sum(cgst_amount) as cgst'
                .', sum(sgst_amount) as sgst, sum(igst_amount) as igst, sum(line_total) as total')
            ->groupBy('hsn_sac', 'gst_percent')
            ->orderBy('hsn_sac')
            ->orderBy('gst_percent')
            ->get();

        $labels = app(SalesInvoiceFilters::class)->labels($filters);
        $applied = app(SalesInvoiceFilters::class)->applied($filters);
        $filteredBy = $this->filteredByLine($selected, $applied, $labels);

        return response()->streamDownload(function () use ($rows, $filteredBy) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            $row = fn (array $cells) => fputcsv($out, $cells);
            $money = fn ($value) => \App\Helpers\CommonHelper::decimal($value);

            $row(['GST summary — sales invoices']);
            $row(['Taken', now()->format('d M Y H:i')]);
            $row(['Filtered by', $filteredBy]);
            $row(['Rows are the invoice items, grouped by HSN/SAC and rate. Drafts and cancelled invoices are excluded.']);
            $row([]);

            $row(['HSN / SAC', 'GST %', 'Invoices', 'Quantity', 'Taxable', 'CGST', 'SGST', 'IGST', 'Total']);

            $totals = ['taxable' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0, 'total' => 0.0];

            foreach ($rows as $line) {
                foreach ($totals as $key => $value) {
                    $totals[$key] = $value + (float) $line->{$key};
                }

                $row([
                    $line->hsn_sac,
                    number_format((float) $line->gst_percent, 2, '.', ''),
                    $line->invoices,
                    number_format((float) $line->quantity, 3, '.', ''),
                    $money($line->taxable),
                    $money($line->cgst),
                    $money($line->sgst),
                    $money($line->igst),
                    $money($line->total),
                ]);
            }

            $row([]);
            $row(['Total', '', '', '', $money($totals['taxable']), $money($totals['cgst']),
                $money($totals['sgst']), $money($totals['igst']), $money($totals['total'])]);
        }, 'gst-summary-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The row of ids a listing had ticked, for "export the selected rows" — the
     * same exporter as the screen's, narrowed. Capped, because a GET URL is not a
     * place to put ten thousand ids.
     *
     * @return array<int, int>
     */
    private function selectedIds(Request $request): array
    {
        $ids = array_map('intval', (array) $request->query('ids', []));

        return array_slice(array_values(array_unique(array_filter($ids))), 0, 500);
    }

    /**
     * One spelling of "what this file was filtered by", used by the invoice CSV
     * and the GST summary — two files that describe the same screen must describe
     * it in the same words.
     *
     * @param  array<int, int>  $selected
     * @param  array<int, array{key: string, label: string, value: string}>  $applied
     * @param  array<string, string>  $labels
     */
    private function filteredByLine(array $selected, array $applied, array $labels): string
    {
        if ($selected !== []) {
            return 'Selected on screen ('.count($selected).')';
        }

        if ($applied === []) {
            return 'Everything';
        }

        return implode(' · ', array_map(
            fn ($chip) => $chip['label'].': '.($labels[$chip['key']] ?? $chip['value']),
            $applied
        ));
    }

    private function sharedData(): array
    {
        $clients = $this->clients();

        return [
            'clients' => $clients,
            /* What each client's record contributes to an invoice, keyed by id.
               The form hands it to the screen as JSON on the option itself, so
               the values a pick lands and the values a `?client_id=` open copies
               come off one list and cannot drift. Only what the client actually
               holds travels; the field list below keeps its shape either way, so
               changing client clears what the last one had. */
            'clientSnapshots' => $this->clientSnapshots($clients),
            'clientSnapshotFields' => array_keys($this->clientSnapshot(new \App\Models\Client)),
            'projects' => $this->projects(),
            'products' => $this->products(),
            'typeOptions' => SalesInvoice::typeOptions(),
            'statusOptions' => SalesInvoice::statusOptions(),
            'currencyOptions' => SalesInvoice::currencyOptions(),
            'gstTypeOptions' => SalesInvoice::gstTypeOptions(),
            'sellerDefaults' => SalesInvoice::defaultSellerDetails(),
            'defaultTerms' => SalesInvoice::defaultTerms(),
            /* The HSN/SAC master the line grid offers: code pick fills the
               rate, and the e-invoice pre-check reads the same table. */
            'hsnCodes' => \Illuminate\Support\Facades\Schema::hasTable('hsn_sac_codes')
                ? \App\Models\HsnSacCode::optionsForForms()
                : [],
        ];
    }

    private function clients()
    {
        return $this->clientAvailable() ? \App\Models\Client::query()->orderBy('company_name')->get() : collect();
    }

    private function projects()
    {
        return $this->projectAvailable() ? \App\Models\Project::query()->latest('id')->get() : collect();
    }

    private function products()
    {
        return $this->productAvailable() ? \App\Models\Product::query()->where('status', 'active')->orderBy('name')->get() : collect();
    }

    private function clientFromRequest(Request $request)
    {
        return $request->query('client_id') ? $this->clientById($request->query('client_id')) : null;
    }

    private function clientById($id)
    {
        return ($id && $this->clientAvailable()) ? \App\Models\Client::find($id) : null;
    }

    private function projectFromRequest(Request $request)
    {
        return ($request->query('project_id') && $this->projectAvailable()) ? \App\Models\Project::find($request->query('project_id')) : null;
    }

    private function clientAvailable(): bool
    {
        return class_exists(\App\Models\Client::class) && Schema::hasTable('clients');
    }

    private function projectAvailable(): bool
    {
        return class_exists(\App\Models\Project::class) && Schema::hasTable('projects');
    }

    private function productAvailable(): bool
    {
        return class_exists(\App\Models\Product::class) && Schema::hasTable('products');
    }
}

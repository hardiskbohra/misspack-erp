<?php

namespace App\Services;

use App\Helpers\DateRanges;
use App\Models\CashflowEntry;
use App\Models\Client;
use App\Models\SalesInvoice;
use App\Models\Vendor;
use App\Models\VendorPaymentEntry;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

/**
 * A statement of account for one party, one period, one currency.
 *
 * The four jobs this exists to remove are the statements the office writes by
 * hand: open the ledger, filter to the client, copy the rows into Excel, add up
 * the balance, convert the vendor's RMB, and paste it into an email. Every one
 * of those steps is a chance to send a number that does not match the books, so
 * the statement is **computed from the ledger at the moment it is opened** —
 * never stored, never a copy that goes stale when a bill is booked late.
 *
 * ## What each side is built from
 *
 * A client's statement pairs the two halves of a receivable: the sales invoices
 * raised (debit) and the money received (credit). Balance = debit − credit, so
 * a positive balance is what the client still owes — a receivable.
 *
 * A vendor's statement is the vendor's **own currency ledger**
 * (`vendor_payment_entries`: credit = bill raised, debit = paid). Balance =
 * credit − debit, so a positive balance is what we still owe — a payable, in
 * the currency the vendor quoted. When a vendor has no currency-ledger rows at
 * all (everything filed only as cashflow), the statement falls back to the
 * cashflow entries rather than printing an empty page.
 *
 * ## Why a statement is per currency
 *
 * A client billed in USD and paid in rupees has two accounts, not one, and
 * adding them together is how a statement becomes wrong by the exchange rate.
 * So a statement covers exactly one currency: rows in it carry the running
 * balance, rows in any other currency are reported separately at the foot of
 * the statement — "also in USD: 2 invoices, 1 receipt" — with a link to issue
 * that statement instead. Nothing is hidden and nothing is added up twice.
 *
 * Money is converted for what is printed beside it, never for the arithmetic:
 * the running balance of a foreign statement is in that foreign currency.
 */
class PartyStatement
{
    /**
     * Ageing buckets, in the order an accountant reads them.
     *
     * "Not due" first, then days *past due* — 31–60 means the due date has
     * passed by a month, not that the bill is a month old. For a vendor, whose
     * bills carry no due date, the age is counted from the bill date and the
     * block says so.
     */
    public const BUCKETS = [
        'current' => 'Not due',
        'd1_30' => '1–30 days',
        'd31_60' => '31–60 days',
        'd61_90' => '61–90 days',
        'd90_plus' => '90+ days',
    ];

    private Carbon $today;

    public function __construct(?Carbon $today = null)
    {
        /* The office's today, not the server's: an ageing bucket that flips at
           UTC midnight would age a bill a day early for a business in IST. */
        $this->today = ($today ?: DateRanges::today())->copy()->startOfDay();
    }

    /* ------------------------------------------------------------- parties */

    /** client · vendor — the same words the rest of the app uses. */
    public static function partyTypes(): array
    {
        return \App\Models\PartyStatementShare::PARTY_TYPES;
    }

    /**
     * The parties that can be sent a statement, for a picker. Capped: a select
     * with ten thousand names is slower than typing three letters.
     */
    public function parties(string $type, ?string $search = null, int $limit = 400): Collection
    {
        $term = trim((string) $search);

        if ($type === 'vendor') {
            if (! class_exists(Vendor::class) || ! Schema::hasTable('vendors')) {
                return collect();
            }

            return Vendor::query()
                ->when($term !== '', fn ($q) => $q->where('vendor_name', 'like', '%'.$term.'%'))
                ->orderBy('vendor_name')
                ->limit($limit)
                ->pluck('vendor_name', 'id');
        }

        if (! class_exists(Client::class) || ! Schema::hasTable('clients')) {
            return collect();
        }

        return Client::query()
            ->when($term !== '', fn ($q) => $q->where('company_name', 'like', '%'.$term.'%'))
            ->orderBy('company_name')
            ->limit($limit)
            ->pluck('company_name', 'id');
    }

    public function findParty(string $type, int $id): Client|Vendor|null
    {
        return $type === 'vendor' ? Vendor::find($id) : Client::find($id);
    }

    public function partyName(string $type, $party): string
    {
        return (string) ($type === 'vendor' ? ($party?->vendor_name ?? '') : ($party?->company_name ?? ''));
    }

    /**
     * The currencies this party keeps accounts in, the one they prefer first.
     *
     * A statement is offered in each of them because each is a different
     * statement — not because one is a conversion of the other.
     */
    public function currencies(string $type, int $id, bool $clientPortal = false): array
    {
        $preferred = strtoupper((string) ($this->findParty($type, $id)?->preferred_currency ?: ''));
        $found = [];

        if ($type === 'vendor') {
            if (Schema::hasTable('vendor_payment_entries')) {
                $found = VendorPaymentEntry::where('vendor_id', $id)->forPartyStatement()
                    ->select('foreign_currency')->distinct()->pluck('foreign_currency')->all();
            }
            /* A payment recorded in the cashflow module posts to the ledger, but
               a name-matched or foreign-currency row does not — and its
               currency still has to be offered, or its statement cannot be
               opened at all. */
            $vendor = $this->findParty('vendor', $id);
            if ($vendor instanceof Vendor) {
                $found = array_merge($found, app(CashflowVendorPaymentSync::class)
                    ->unlinkedCashflow($vendor)->pluck('currency')->all());
            }
        } elseif ($clientPortal) {
            $client = $this->findParty('client', $id);
            if ($client instanceof Client) {
                $invoices = $this->clientPortalInvoices($client);
                /* Project receipts are ledger entries now, and the two reads
                   overlap on purpose: an entry tagged to a published project may
                   also be tagged to a published invoice, so the invoice read
                   excludes what the project read already found — one row, one
                   credit, whichever door it arrived by. */
                [$projectReceipts, $receipts] = $this->clientPortalReceipts($id, $invoices);

                $found = array_merge(
                    $invoices->pluck('currency')->all(),
                    $projectReceipts->pluck('currency')->all(),
                    $receipts->pluck('currency')->all()
                );
            }
        } else {
            if (Schema::hasTable('sales_invoices')) {
                $found = SalesInvoice::where('client_id', $id)
                    ->select('currency')->distinct()->pluck('currency')->all();
            }
            if (Schema::hasTable('cashflow_entries')) {
                $found = array_merge($found, CashflowEntry::where('client_id', $id)->customerMoney()
                    ->select('currency')->distinct()->pluck('currency')->all());
            }
        }

        $found = array_values(array_unique(array_filter(array_map(
            fn ($code) => strtoupper((string) $code),
            $found
        ))));

        sort($found);

        if ($preferred === '') {
            $preferred = $type === 'vendor'
                ? (string) ($found[0] ?? 'RMB')
                : 'INR';
        }

        return array_values(array_unique(array_merge([$preferred], $found)));
    }

    /** The statement currency when nobody has chosen: what the party quotes in. */
    public function defaultCurrency(string $type, int $id): string
    {
        $currencies = $this->currencies($type, $id);
        $fallback = $currencies[0] ?? ($type === 'vendor' ? 'RMB' : 'INR');

        /* A vendor quotes in one currency and is often paid in another. Opening
           on the quoted currency when nothing has been filed in it shows an
           empty statement beside a payment that exists — so for a vendor, the
           first currency with something in it wins, preferred first. */
        if ($type !== 'vendor' || count($currencies) < 2) {
            return $fallback;
        }

        foreach ($currencies as $currency) {
            if ($this->vendorCurrencyHasRows($id, $currency)) {
                return $currency;
            }
        }

        return $fallback;
    }

    /** Whether any ledger or cashflow row is filed against a vendor in one currency. */
    private function vendorCurrencyHasRows(int $vendorId, string $currency): bool
    {
        $vendor = $this->findParty('vendor', $vendorId);
        $ledgerCurrency = strtoupper((string) ($vendor?->preferred_currency ?: 'RMB'));

        if (Schema::hasTable('vendor_payment_entries')) {
            $exists = VendorPaymentEntry::query()->forPartyStatement()
                ->where('vendor_id', $vendorId)
                ->where(function ($query) use ($currency, $ledgerCurrency) {
                    $query->where('foreign_currency', $currency);

                    if ($ledgerCurrency === $currency) {
                        $query->orWhere(function ($blank) {
                            $blank->whereNull('foreign_currency')->orWhere('foreign_currency', '');
                        });
                    }
                })
                ->exists();

            if ($exists) {
                return true;
            }
        }

        if ($vendor instanceof Vendor) {
            return app(CashflowVendorPaymentSync::class)->unlinkedCashflow($vendor)
                ->contains(fn ($entry) => strtoupper((string) ($entry->currency ?: 'INR')) === $currency);
        }

        return false;
    }

    /** The month the office is closing when the screen opens. */
    public function defaultPeriod(): array
    {
        $preset = DateRanges::presets($this->today)['this_month'];

        return [Carbon::parse($preset['from']), Carbon::parse($preset['to'])];
    }

    /* ------------------------------------------------------------ the list */

    /**
     * One line per party **and currency**: what the statements surface shows.
     *
     * Grouping by currency rather than by party is deliberate. A vendor billed
     * in RMB and paid in rupees has two balances, and a single line would have
     * to either add them (wrong) or pick one (a lie by omission). Two lines is
     * what the ledger actually says.
     *
     * Pass "all" to list every currency; monetary totals are then null, never mixed.
     * @return array{rows: array<int, array<string, mixed>>, totals: array<string, float|int|null>}
     */
    public function activity(string $type, ?string $from, ?string $to, ?string $search = null, ?string $currency = null): array
    {
        $currency = strtoupper((string) ($currency ?: 'INR'));
        $parties = $this->parties($type, $search);
        $ids = $parties->keys()->map(fn ($id) => (int) $id)->all();

        $lines = [];

        if ($ids !== []) {
            $lines = $type === 'vendor'
                ? $this->vendorActivity($ids, $from, $to)
                : $this->clientActivity($ids, $from, $to);
        }

        $rows = [];
        $totals = ['debit' => 0.0, 'credit' => 0.0, 'closing' => 0.0, 'parties' => 0, 'balanced' => 0];

        foreach ($lines as $key => $line) {
            if ($currency !== 'ALL' && $line['currency'] !== $currency) {
                continue;
            }

            /* The columns are the ledger's own — client: debit = invoice
               raised, credit = receipt; vendor: credit = bill, debit = payment
               — so the balance moves the way that party's account moves, and
               the sign is decided once, by type. */
            $movement = $type === 'vendor'
                ? $line['credit'] - $line['debit']
                : $line['debit'] - $line['credit'];
            $closing = round($line['opening'] + $movement, 3);

            /* A party with no movement this period but a balance carried into
               it still belongs on the list — that is exactly the statement
               somebody forgot to send. */
            if ($line['count'] === 0 && abs($closing) < 0.0005) {
                continue;
            }

            [$partyId, $code] = explode('|', $key);

            $rows[] = [
                'party_id' => (int) $partyId,
                'currency' => $line['currency'],
                'name' => (string) ($parties[(int) $partyId] ?? 'Unknown'),
                'opening' => round($line['opening'], 3),
                'debit' => round($line['debit'], 3),
                'credit' => round($line['credit'], 3),
                'closing' => $closing,
                'count' => (int) $line['count'],
                'last_date' => $line['last_date'],
            ];

            if ($currency !== 'ALL') {
                $totals['debit'] += $line['debit'];
                $totals['credit'] += $line['credit'];
                $totals['closing'] += $closing;
            }
            $totals['balanced'] += abs($closing) >= 0.0005 ? 1 : 0;
        }

        usort($rows, fn ($a, $b) => [$b['last_date'] ?? '', $a['name']] <=> [$a['last_date'] ?? '', $b['name']]);

        $totals['parties'] = count($rows);
        $totals['debit'] = round($totals['debit'], 3);
        $totals['credit'] = round($totals['credit'], 3);
        $totals['closing'] = round($totals['closing'], 3);

        if ($currency === 'ALL') {
            $totals['debit'] = $totals['credit'] = $totals['closing'] = null;
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /** @param array<int, int> $ids */
    private function clientActivity(array $ids, ?string $from, ?string $to): array
    {
        $lines = [];

        $add = function (int $partyId, string $code, string $date, float $debit, float $credit, ?int $count) use (&$lines, $from, $to) {
            // These sources are SQL DATE columns; Eloquent may append midnight.
            $date = substr($date, 0, 10);
            $key = $partyId.'|'.$code;
            $lines[$key] ??= [
                'currency' => $code, 'opening' => 0.0, 'debit' => 0.0, 'credit' => 0.0,
                'count' => 0, 'last_date' => null,
            ];

            $before = $from !== null && $date < $from;
            $after = $to !== null && $date > $to;

            if ($before) {
                $lines[$key]['opening'] += $debit - $credit;

                return;
            }

            if ($after) {
                return;
            }

            $lines[$key]['debit'] += $debit;
            $lines[$key]['credit'] += $credit;
            $lines[$key]['count'] += $count ?? 1;
            $lines[$key]['last_date'] = max((string) $lines[$key]['last_date'], $date) ?: $date;
        };

        if (Schema::hasTable('sales_invoices')) {
            SalesInvoice::query()
                ->whereIn('client_id', $ids)
                ->where('status', '!=', 'cancelled')
                /* A proforma that has become a tax invoice is not a second
                   receivable: the tax invoice stands for that money. */
                ->notSuperseded()
                ->selectRaw('id, client_id, currency, invoice_date, total_amount, amount_paid, cash_converted_total_amount'
                    .(Schema::hasColumn('sales_invoices', 'tax_converted_total_amount') ? ', tax_converted_total_amount' : ''))
                ->when(SalesInvoice::notesTableExists(), fn ($query) => $query->with('adjustments'))
                ->chunk(500, function ($invoices) use ($add) {
                    foreach ($invoices as $invoice) {
                        $add(
                            (int) $invoice->client_id,
                            strtoupper((string) ($invoice->currency ?: 'INR')),
                            (string) $invoice->invoice_date,
                            $invoice->receivableTotal(),
                            0.0,
                            1
                        );
                        if ((float) $invoice->amount_paid > 0) {
                            $add((int) $invoice->client_id, strtoupper((string) ($invoice->currency ?: 'INR')),
                                (string) $invoice->invoice_date, 0.0, (float) $invoice->amount_paid, 0);
                        }
                        foreach ($invoice->liveNotes() as $note) {
                            $add((int) $invoice->client_id, strtoupper((string) ($invoice->currency ?: 'INR')),
                                (string) $note->note_date, $note->kind === 'debit' ? $note->appliedAmount() : 0.0,
                                $note->kind === 'credit' ? $note->appliedAmount() : 0.0, 0);
                        }
                    }
                });
        }

        if (Schema::hasTable('cashflow_entries')) {
            foreach ($this->clientReceipts($ids) as $entry) {
                /* Columns as the statement prints them — a refund sits in the
                   debit column on both screens, so the list and the statement
                   cannot disagree about where the money went. */
                $add(
                    (int) $entry->client_id,
                    strtoupper((string) ($entry->currency ?: 'INR')),
                    (string) $entry->entry_date,
                    (float) $entry->debit_amount,
                    (float) $entry->credit_amount,
                    1
                );
            }
        }

        return $lines;
    }

    /**
     * A client's statement rows from the cashflow side. A refund paid out
     * (debit_amount) is money moving the other way on the same account, so it
     * is signed here and unwound into the right column when the statement is
     * built.
     */
    private function clientReceipts(array $ids, ?int $limit = null, ?string $legacyName = null): Collection
    {
        $hasAllocations = Schema::hasTable('cashflow_allocations') && Schema::hasTable('sales_invoices');
        $hasInvoiceLink = Schema::hasColumn('cashflow_entries', 'sales_invoice_id') && Schema::hasTable('sales_invoices');
        $query = CashflowEntry::query()->customerMoney()->where(function ($query) use ($ids, $legacyName, $hasAllocations, $hasInvoiceLink) {
            $query->whereIn('client_id', $ids);
            if ($legacyName !== null && $legacyName !== '') {
                $query->orWhere(fn ($legacy) => $legacy->whereNull('client_id')->where('related_party_type', 'client')
                    ->where('related_party_name', 'like', '%'.$legacyName.'%'));
            }
            if ($hasInvoiceLink) $query->orWhereHas('salesInvoice', fn ($invoice) => $invoice->whereIn('client_id', $ids));
            if ($hasAllocations) $query->orWhereHas('allocations.salesInvoice', fn ($invoice) => $invoice->whereIn('client_id', $ids));
        })->orderBy('entry_date')->orderBy('id');
        if ($hasInvoiceLink) $query->with('salesInvoice');
        if ($hasAllocations) $query->with('allocations.salesInvoice');
        $rows = collect();
        foreach ($query->get() as $entry) {
            $owner = (int) $entry->client_id;
            if (! $owner && $legacyName !== null && $entry->related_party_type === 'client'
                && str_contains(mb_strtolower((string) $entry->related_party_name), mb_strtolower($legacyName))) {
                $owner = (int) ($ids[0] ?? 0);
            }
            $direct = $hasInvoiceLink ? $entry->salesInvoice : null;
            if ($direct && $direct->client_id) $owner = (int) $direct->client_id;
            $allocations = $hasAllocations ? $entry->allocations : collect();
            // A direct link is already the whole receipt. Mixed debit/credit
            // legacy rows cannot safely be apportioned, so retain their owner.
            if ($direct || $allocations->isEmpty() || ((float) $entry->credit_amount > 0 && (float) $entry->debit_amount > 0)) {
                if (in_array($owner, $ids, true)) {
                    $copy = clone $entry; $copy->client_id = $owner; $rows->push($copy);
                }
                continue;
            }
            $applied = 0.0;
            foreach ($allocations as $allocation) {
                $invoice = $allocation->salesInvoice;
                if (! $invoice || ! $invoice->client_id || $invoice->status === 'cancelled' || $invoice->isSuperseded()) continue;
                $applied += (float) $allocation->amount;
                $target = (int) $invoice->client_id;
                if (! in_array($target, $ids, true)) continue;
                $copy = clone $entry;
                $copy->client_id = $target;
                $copy->currency = $allocation->document_currency ?: $invoice->currency ?: $entry->currency;
                $copy->credit_amount = $entry->isMoneyOut() ? 0 : $allocation->documentAmount();
                $copy->debit_amount = $entry->isMoneyOut() ? $allocation->documentAmount() : 0;
                $copy->invoice_bill_number = $invoice->invoice_number;
                $rows->push($copy);
            }
            // Reversed portions stay in the original bank row and are offset
            // by their separately labelled ledger entry; only active invoice
            // allocations move to their invoice owners and currencies.
            $remaining = round(max($entry->amountMoved() - $applied, 0), 3);
            if ($remaining >= 0.001 && in_array($owner, $ids, true)) {
                $copy = clone $entry;
                $copy->client_id = $owner;
                $copy->credit_amount = $entry->isMoneyOut() ? 0 : $remaining;
                $copy->debit_amount = $entry->isMoneyOut() ? $remaining : 0;
                $rows->push($copy);
            }
        }
        return $limit ? $rows->take($limit)->values() : $rows;
    }

    /** @param array<int, int> $ids */
    private function vendorActivity(array $ids, ?string $from, ?string $to): array
    {
        $lines = [];
        $withLedger = [];

        $add = function (int $partyId, string $code, string $date, float $debit, float $credit) use (&$lines, &$withLedger, $from, $to) {
            // Compare calendar dates, not a cast DATE's midnight timestamp.
            $date = substr($date, 0, 10);
            $key = $partyId.'|'.$code;
            $withLedger[$partyId] = true;

            $lines[$key] ??= [
                'currency' => $code, 'opening' => 0.0, 'debit' => 0.0, 'credit' => 0.0,
                'count' => 0, 'last_date' => null,
            ];

            /* Vendor balance runs the other way: a bill (credit) increases what
               we owe, a payment (debit) reduces it. */
            $movement = $credit - $debit;

            if ($from !== null && $date < $from) {
                $lines[$key]['opening'] += $movement;

                return;
            }

            if ($to !== null && $date > $to) {
                return;
            }

            $lines[$key]['debit'] += $debit;
            $lines[$key]['credit'] += $credit;
            $lines[$key]['count']++;
            $lines[$key]['last_date'] = max((string) $lines[$key]['last_date'], $date) ?: $date;
        };

        if (Schema::hasTable('vendor_payment_entries')) {
            VendorPaymentEntry::query()->forPartyStatement()
                ->whereIn('vendor_id', $ids)
                ->selectRaw('vendor_id, foreign_currency, transaction_date, transaction_type, foreign_amount')
                ->chunk(500, function ($entries) use ($add) {
                    foreach ($entries as $entry) {
                        $amount = (float) $entry->foreign_amount;
                        $isBill = $entry->transaction_type !== 'debit';

                        $add(
                            (int) $entry->vendor_id,
                            strtoupper((string) ($entry->foreign_currency ?: 'RMB')),
                            (string) $entry->transaction_date,
                            $isBill ? 0.0 : $amount,
                            $isBill ? $amount : 0.0
                        );
                    }
                });
        }

        /* The fallback for a vendor whose money was only ever filed as a
           cashflow row: a statement built from nothing would read as "you owe
           nothing", which is worse than one built from the ledger we do have. */
        $withoutLedger = array_values(array_diff($ids, array_keys($withLedger)));

        if ($withoutLedger !== [] && Schema::hasTable('cashflow_entries')) {
            foreach ($this->vendorCashflowRows($withoutLedger) as $entry) {
                $add(
                    (int) $entry->vendor_id,
                    strtoupper((string) ($entry->currency ?: 'INR')),
                    (string) $entry->entry_date,
                    (float) $entry->debit_amount,
                    (float) $entry->credit_amount
                );
            }
        }

        return $lines;
    }

    private function vendorCashflowRows(array $ids): Collection
    {
        return CashflowEntry::query()
            ->whereIn('vendor_id', $ids)
            ->selectRaw('vendor_id, currency, entry_date, credit_amount, debit_amount')
            ->orderBy('entry_date')
            ->get();
    }

    /* --------------------------------------------------------- the statement */

    /**
     * The statement itself.
     *
     * @return array<string, mixed>|null null when the party does not exist
     */
    public function build(string $type, int $id, ?string $from, ?string $to, array $options = []): ?array
    {
        $party = $this->findParty($type, $id);

        if (! $party) {
            return null;
        }

        /* Dates arrive from a query string; they are compared as Y-m-d strings
           further down, so they are read once, here — and a value that is not a
           date (a range name, an empty box, a stale link) is no date at all,
           rather than a 500 in the middle of a statement. */
        $from = DateRanges::normalise($from);
        $to = DateRanges::normalise($to);

        $requested = strtoupper(trim((string) ($options['currency'] ?? '')));
        $currency = $requested !== '' ? $requested : $this->defaultCurrency($type, $id);
        $clientPortal = $type === 'client' && (bool) ($options['client_portal'] ?? false);
        $rows = $this->statementRows($type, $party, $currency, $clientPortal);

        [$opening, $moving] = $this->splitOpening($rows, $from, $to);

        $sign = $type === 'vendor' ? -1 : 1; // balance = sign × (debit − credit)
        // Earlier rows must use the same payable/receivable sign as movement.
        $opening *= $sign;
        $running = $opening;
        $debit = 0.0;
        $credit = 0.0;

        foreach ($moving as $index => $row) {
            $running += $sign * ($row['debit'] - $row['credit']);
            $debit += $row['debit'];
            $credit += $row['credit'];
            $moving[$index]['balance'] = round($running, 3);
        }

        $statement = [
            'party' => $this->partyProfile($type, $party),
            'party_type' => $type,
            'party_id' => $id,
            'currency' => $currency,
            'has_foreign' => $currency !== 'INR',
            'direction' => $type === 'vendor' ? 'payable' : 'receivable',
            'period' => [
                'from' => $from ? Carbon::parse($from)->startOfDay() : null,
                'to' => $to ? Carbon::parse($to)->endOfDay() : null,
                'label' => $this->periodLabel($from, $to),
                'key' => DateRanges::keyOf($from, $to, $this->today),
            ],
            'rows' => array_values($moving),
            'opening' => round($opening, 3),
            'totals' => [
                'debit' => round($debit, 3),
                'credit' => round($credit, 3),
                'closing' => round($running, 3),
                'count' => count($moving),
            ],
            'other_currencies' => $this->otherCurrencies($type, $party, $currency, $from, $to, $clientPortal),
            'generated_at' => Carbon::now(config('app.business_timezone', 'Asia/Kolkata')),
            'issuer' => SalesInvoice::defaultSellerDetails(),
        ];

        $statement['ageing'] = ($options['ageing'] ?? true) && ! $clientPortal
            ? $this->ageing($type, $id, $currency)
            : null;

        $statement['uses_vendor_ledger'] = $type === 'vendor'
            && Schema::hasTable('vendor_payment_entries')
            && VendorPaymentEntry::where('vendor_id', $id)->forPartyStatement()->exists();
        /* Rupee cashflow rows no ledger row stands behind; the note says so
           rather than claiming the ledger is the whole story. */
        $statement['uses_cashflow'] = $type === 'vendor'
            && collect($statement['rows'])->contains(fn ($row) => ($row['kind'] ?? null) === 'entry');
        $statement['source_note'] = $this->sourceNote($statement);

        return $statement;
    }

    /** @return array<int, array<string, mixed>> */
    private function statementRows(string $type, $party, string $currency, bool $clientPortal = false): array
    {
        return $type === 'vendor'
            ? $this->vendorStatementRows($party, $currency)
            : $this->clientStatementRows($party, $currency, $clientPortal);
    }

    /** @return array<int, array<string, mixed>> */
    private function clientStatementRows(Client $client, string $currency, bool $clientPortal = false): array
    {
        $rows = [];
        $projectReceipts = collect();

        if ($clientPortal) {
            $invoices = $this->clientPortalInvoices($client);
            [$projectReceipts, $entries] = $this->clientPortalReceipts((int) $client->id, $invoices);
        } else {
            $invoices = Schema::hasTable('sales_invoices')
                ? SalesInvoice::query()
                    ->where('client_id', $client->id)
                    ->where('status', '!=', 'cancelled')
                    ->notSuperseded()
                    ->orderBy('invoice_date')->orderBy('id')
                    ->get()
                : collect();
            $entries = Schema::hasTable('cashflow_entries')
                ? $this->clientReceipts([(int) $client->id], null, (string) $client->company_name)
                : collect();
        }

        foreach ($invoices as $invoice) {
            if (strtoupper((string) ($invoice->currency ?: 'INR')) !== $currency) {
                continue;
            }

            $rows[] = [
                'date' => $invoice->invoice_date,
                'particular' => 'Sales invoice'.($invoice->invoice_type ? ' ('.$invoice->invoice_type.')' : ''),
                'reference' => $invoice->invoice_number,
                'status' => method_exists($invoice, 'statusLabel') ? $invoice->statusLabel() : null,
                'debit' => $invoice->receivableTotal(),
                'credit' => 0.0,
                'kind' => 'invoice',
            ];

            $openingReceipt = (float) $invoice->amount_paid;
            if ($openingReceipt > 0) {
                $rows[] = [
                    'date' => $invoice->invoice_date,
                    'particular' => 'Advance recorded on invoice',
                    'reference' => $invoice->invoice_number,
                    'status' => null,
                    'debit' => 0.0,
                    'credit' => $openingReceipt,
                    'kind' => 'receipt',
                ];
            }
        }

        foreach ($this->clientNoteRows($invoices) as $noteRow) {
            if ($noteRow['currency'] !== $currency) continue;
            unset($noteRow['currency']);
            $rows[] = $noteRow;
        }

        $reversalIds = Schema::hasTable('invoice_payment_reversals')
            ? DB::table('invoice_payment_reversals')->whereIn('reversal_entry_id', $entries->pluck('id')->unique())
                ->pluck('reversal_entry_id')->map(fn ($id) => (int) $id)->all()
            : [];
        foreach ($entries as $entry) {
            if (strtoupper((string) ($entry->currency ?: 'INR')) !== $currency) {
                continue;
            }

            $credit = (float) $entry->credit_amount;
            $debit = (float) $entry->debit_amount;

            $rows[] = [
                'date' => $entry->entry_date,
                'particular' => in_array((int) $entry->id, $reversalIds, true)
                    ? 'ERP invoice deletion offset (not a bank refund)'
                    : ($credit > 0 ? 'Receipt' : 'Refund / payment out'),
                'reference' => $entry->invoice_bill_number ?: $entry->bank_reference_number,
                'status' => method_exists($entry, 'statusLabel') ? $entry->statusLabel() : null,
                'debit' => $debit,
                'credit' => $credit,
                'kind' => 'receipt',
            ];
        }

        foreach ($projectReceipts as $receipt) {
            if (strtoupper((string) ($receipt->currency ?: 'INR')) !== $currency) {
                continue;
            }

            $projectName = $receipt->project?->name;
            $rows[] = [
                'date' => $receipt->entry_date,
                'particular' => $projectName ? 'Project receipt · '.$projectName : 'Project receipt',
                'reference' => $receipt->bank_reference_number ?: $receipt->invoice_bill_number,
                'status' => method_exists($receipt, 'statusLabel') ? $receipt->statusLabel() : null,
                'debit' => 0.0,
                'credit' => (float) $receipt->credit_amount,
                'kind' => 'receipt',
            ];
        }

        usort($rows, fn ($a, $b) => [$a['date'], $a['kind'] === 'invoice' ? 0 : 1] <=> [$b['date'], $b['kind'] === 'invoice' ? 0 : 1]);

        return $rows;
    }

    /** Issued note documents retain their own history; their current application follows the invoice. */
    private function clientNoteRows(Collection $invoices): array
    {
        if (! SalesInvoice::notesTableExists() || $invoices->isEmpty()) return [];
        if ($invoices instanceof \Illuminate\Database\Eloquent\Collection) $invoices->loadMissing('adjustments');
        $rows = [];
        foreach ($invoices as $invoice) {
            foreach ($invoice->liveNotes() as $note) {
                $rows[] = [
                    'currency' => strtoupper((string) ($invoice->currency ?: 'INR')),
                    'date' => $note->note_date, 'particular' => $note->kindLabel(),
                    'reference' => $note->number, 'status' => 'Issued',
                    'debit' => $note->kind === 'debit' ? $note->appliedAmount() : 0.0,
                    'credit' => $note->kind === 'credit' ? $note->appliedAmount() : 0.0,
                    'kind' => 'note',
                ];
            }
        }
        return $rows;
    }

    /** ERP invoices that the office has explicitly published to this client. */
    private function clientPortalInvoices(Client $client): Collection
    {
        if (! Schema::hasTable('sales_invoices') || ! Schema::hasColumn('sales_invoices', 'show_client_portal')) {
            return collect();
        }

        return SalesInvoice::query()
            ->where('client_id', $client->id)
            ->where('show_client_portal', true)
            ->where('status', '!=', 'draft')
            ->where('status', '!=', 'cancelled')
            ->notSuperseded()
            ->orderBy('invoice_date')->orderBy('id')
            ->get();
    }

    /** Partition published project and invoice slices without counting either twice. */
    private function clientPortalReceipts(int $clientId, Collection $invoices): array
    {
        $invoiceIds = $invoices->pluck('id')->map(fn ($id) => (int) $id)->all();
        $projects = ProjectReceipts::forClient($clientId)->reject(fn ($receipt) =>
            $receipt->projectReceiptAllocationId && in_array($receipt->projectReceiptSalesInvoiceId, $invoiceIds, true)
        )->values();
        // Direct project rows already represent the whole cashflow. An
        // allocation is only a slice and must not suppress unrelated slices.
        $directIds = $projects->filter(fn ($receipt) => ! $receipt->projectReceiptAllocationId)->pluck('id')->all();
        return [$projects, $this->clientPortalInvoiceCashflowEntries($clientId, $invoiceIds, $directIds)];
    }

    /** Ledger receipts linked to a published invoice and fully booked. */
    private function clientPortalInvoiceCashflowEntries(int $clientId, array $invoiceIds, array $excludeIds = []): Collection
    {
        if ($invoiceIds === []
            || ! Schema::hasTable('cashflow_entries')
            || ! Schema::hasColumn('cashflow_entries', 'client_id')
            || ! Schema::hasColumn('cashflow_entries', 'sales_invoice_id')
            || ! Schema::hasColumn('cashflow_entries', 'accounting_status')
            || ! Schema::hasColumn('cashflow_entries', 'transaction_type')) {
            return collect();
        }
        $hasAllocations = Schema::hasTable('cashflow_allocations');
        $query = CashflowEntry::query()->customerMoney()->whereIn('accounting_status', ['booked', 'reconciled'])
            ->whereIn('transaction_type', ['credit', 'debit'])
            ->where(function ($query) use ($clientId, $invoiceIds, $hasAllocations) {
                $query->where(fn ($direct) => $direct->where('client_id', $clientId)->whereIn('sales_invoice_id', $invoiceIds));
                if ($hasAllocations) $query->orWhereHas('allocations', fn ($allocation) => $allocation->whereIn('sales_invoice_id', $invoiceIds));
            })->orderBy('entry_date')->orderBy('id');
        if ($hasAllocations) $query->with('allocations.salesInvoice');
        $rows = collect();
        foreach ($query->get() as $entry) {
            if ((int) $entry->client_id === $clientId && in_array((int) $entry->sales_invoice_id, $invoiceIds, true)
                && ! in_array((int) $entry->id, $excludeIds, true)) $rows->push($entry);
            if (! $hasAllocations || $entry->sales_invoice_id) continue;
            foreach ($entry->allocations as $allocation) {
                $invoice = $allocation->salesInvoice;
                if (! $invoice || (int) $invoice->client_id !== $clientId || ! in_array((int) $invoice->id, $invoiceIds, true)) continue;
                $copy = clone $entry;
                $copy->currency = $allocation->document_currency ?: $invoice->currency ?: $entry->currency;
                $copy->credit_amount = $entry->isMoneyOut() ? 0 : $allocation->documentAmount();
                $copy->debit_amount = $entry->isMoneyOut() ? $allocation->documentAmount() : 0;
                $copy->invoice_bill_number = $invoice->invoice_number;
                $rows->push($copy);
            }
        }
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function vendorStatementRows(Vendor $vendor, string $currency): array
    {
        $rows = [];
        $ledgerCurrency = strtoupper((string) ($vendor->preferred_currency ?: 'RMB'));
        $entries = Schema::hasTable('vendor_payment_entries')
            ? VendorPaymentEntry::query()->forPartyStatement()
                ->where('vendor_id', $vendor->id)->orderBy('transaction_date')->orderBy('id')->get()
                ->filter(fn ($entry) => strtoupper((string) ($entry->foreign_currency ?: $ledgerCurrency)) === $currency)
            : collect();

        /* A mirrored cashflow row is excluded so a payment is never printed
           twice. Name-matched, foreign or other unlinked cashflow can coexist
           with ledger rows and is still included. */
        $cashflows = app(CashflowVendorPaymentSync::class)->unlinkedCashflow($vendor)
            ->filter(fn ($entry) => strtoupper((string) ($entry->currency ?: 'INR')) === $currency);
        $projects = app(VendorStatementProjects::class)->forRows($vendor, $entries, $cashflows);

        foreach ($entries as $entry) {
            $amount = (float) $entry->foreign_amount;
            $isBill = $entry->transaction_type !== 'debit';

            $rows[] = [
                'date' => $entry->transaction_date,
                'particular' => $this->vendorParticular($entry),
                'project_names' => $projects['ledger'][$entry->id] ?? [],
                'reference' => $entry->invoice_number ?: $entry->bank_reference_number,
                'status' => method_exists($entry, 'statusLabel') ? $entry->statusLabel() : null,
                'debit' => $isBill ? 0.0 : $amount,
                'credit' => $isBill ? $amount : 0.0,
                'kind' => $isBill ? 'bill' : 'payment',
                'rate' => (float) $entry->exchange_rate,
                'inr' => (float) $entry->amount_in_inr,
            ];
        }

        foreach ($cashflows as $entry) {
            $rows[] = [
                'date' => $entry->entry_date,
                'particular' => (string) $entry->particular,
                'project_names' => $projects['cashflow'][$entry->id] ?? [],
                'reference' => $entry->invoice_bill_number ?: $entry->bank_reference_number,
                'status' => method_exists($entry, 'statusLabel') ? $entry->statusLabel() : null,
                'debit' => (float) $entry->debit_amount,
                'credit' => (float) $entry->credit_amount,
                'kind' => 'entry',
            ];
        }

        usort($rows, function ($left, $right) {
            $leftDate = $left['date'] instanceof Carbon ? $left['date']->toDateString() : (string) $left['date'];
            $rightDate = $right['date'] instanceof Carbon ? $right['date']->toDateString() : (string) $right['date'];

            return $leftDate <=> $rightDate;
        });

        return $rows;
    }

    private function vendorParticular(VendorPaymentEntry $entry): string
    {
        if (filled($entry->particular)) {
            return (string) $entry->particular;
        }

        $kind = $entry->transaction_type === 'debit'
            ? 'Paid to vendor'
            : ($entry->entry_category === 'order' ? 'Purchase order' : 'Bill received');
        $category = $entry->entry_category ? ' · '.ucfirst((string) $entry->entry_category) : '';

        return $kind.$category;
    }

    /**
     * Cashflow rows for a party by id **or** by the name written on them — the
     * same both-ways match the vendor page and the archive already use, because
     * older rows were filed before the id columns were filled in.
     */
    private function partyCashflow(int $partyId, string $type, string $name): Collection
    {
        return CashflowEntry::query()
            ->where(function ($query) use ($partyId, $type, $name) {
                /* The id column the party type owns — never both. A client with
                   id 5 and a vendor with id 5 are two different parties, and
                   matching either column would put one's money on the other's
                   statement. */
                $query->where($type === 'vendor' ? 'vendor_id' : 'client_id', $partyId)
                    ->orWhere(function ($nested) use ($type, $name) {
                        $nested->where('related_party_type', $type)
                            ->where('related_party_name', 'like', '%'.$name.'%');
                    });
            })
            ->orderBy('entry_date')->orderBy('id')
            ->get();
    }

    /** Earlier rows open the period; only rows within it run the balance. */
    private function splitOpening(array $rows, ?string $from, ?string $to): array
    {
        $opening = 0.0;
        $moving = [];

        foreach ($rows as $row) {
            $date = $row['date'] instanceof Carbon ? $row['date']->toDateString() : (string) $row['date'];

            if ($from !== null && $date < $from) {
                $opening += (float) $row['debit'] - (float) $row['credit'];

                continue;
            }

            if ($to !== null && $date !== '' && $date > $to) {
                continue;
            }

            $moving[] = $row;
        }

        return [$opening, $moving];
    }

    /** Rows in a currency other than this statement's, so the foot can own up. */
    private function otherCurrencies(string $type, $party, string $currency, ?string $from, ?string $to, bool $clientPortal = false): array
    {
        $found = [];

        $collect = function (array $candidateRows) use (&$found, $currency, $from, $to) {
            foreach ($candidateRows as $row) {
                if ($row['currency'] === $currency) {
                    continue;
                }

                $date = $row['date'] instanceof Carbon ? $row['date']->toDateString() : (string) $row['date'];

                if ($from !== null && $date < $from) {
                    continue;
                }
                if ($to !== null && $date > $to) {
                    continue;
                }

                $found[$row['currency']] ??= ['currency' => $row['currency'], 'debit' => 0.0, 'credit' => 0.0, 'rows' => 0];
                $found[$row['currency']]['debit'] += (float) $row['debit'];
                $found[$row['currency']]['credit'] += (float) $row['credit'];
                $found[$row['currency']]['rows']++;
            }
        };

        /* The same rows the statement uses, in every currency — one pass per
           source, so the foot cannot disagree with the body. The vendor
           fallback is decided by whether the vendor has *any* currency-ledger
           rows, exactly as `vendorStatementRows` decides it. */
        if ($type === 'vendor') {
            /* The same two sources the body reads: the currency ledger, and the
               cashflow rows no ledger row stands behind. */
            if (Schema::hasTable('vendor_payment_entries')) {
                /* A ledger row with no currency is in the vendor's own, exactly
                   as `vendorStatementRows` reads it — not in rupees. */
                $ledgerCurrency = strtoupper((string) ($party->preferred_currency ?: 'RMB'));

                $collect(VendorPaymentEntry::where('vendor_id', $party->id)->forPartyStatement()->get()
                    ->map(fn ($entry) => [
                        'currency' => strtoupper((string) ($entry->foreign_currency ?: $ledgerCurrency)),
                        'date' => $entry->transaction_date,
                        'debit' => $entry->transaction_type === 'debit' ? (float) $entry->foreign_amount : 0.0,
                        'credit' => $entry->transaction_type === 'debit' ? 0.0 : (float) $entry->foreign_amount,
                    ])->all());
            }

            if (Schema::hasTable('cashflow_entries') && $party instanceof Vendor) {
                $collect(app(CashflowVendorPaymentSync::class)->unlinkedCashflow($party)
                    ->map(fn ($entry) => [
                        'currency' => strtoupper((string) ($entry->currency ?: 'INR')),
                        'date' => $entry->entry_date,
                        'debit' => (float) $entry->debit_amount,
                        'credit' => (float) $entry->credit_amount,
                    ])->all());
            }
        } elseif ($clientPortal) {
            $invoices = $this->clientPortalInvoices($party);
            [$receipts, $entries] = $this->clientPortalReceipts((int) $party->id, $invoices);

            $collect($invoices->map(fn ($invoice) => [
                'currency' => strtoupper((string) ($invoice->currency ?: 'INR')),
                'date' => $invoice->invoice_date,
                'debit' => $invoice->receivableTotal(),
                'credit' => 0.0,
            ])->all());

            $collect($this->clientNoteRows($invoices));
            $collect($invoices->filter(fn ($invoice) => (float) $invoice->amount_paid > 0)
                ->map(fn ($invoice) => [
                    'currency' => strtoupper((string) ($invoice->currency ?: 'INR')),
                    'date' => $invoice->invoice_date,
                    'debit' => 0.0,
                    'credit' => (float) $invoice->amount_paid,
                ])->all());

            $collect($entries->map(fn ($entry) => [
                'currency' => strtoupper((string) ($entry->currency ?: 'INR')),
                'date' => $entry->entry_date,
                'debit' => (float) $entry->debit_amount,
                'credit' => (float) $entry->credit_amount,
            ])->all());

            $collect($receipts->map(fn ($receipt) => [
                'currency' => strtoupper((string) ($receipt->currency ?: 'INR')),
                'date' => $receipt->entry_date,
                'debit' => 0.0,
                'credit' => (float) $receipt->credit_amount,
            ])->all());
        } else {
            if (Schema::hasTable('sales_invoices')) {
                $invoices = SalesInvoice::where('client_id', $party->id)->where('status', '!=', 'cancelled')
                    ->notSuperseded()->get();
                $collect($invoices->map(fn ($invoice) => [
                        'currency' => strtoupper((string) ($invoice->currency ?: 'INR')),
                        'date' => $invoice->invoice_date,
                        'debit' => $invoice->receivableTotal(),
                        'credit' => 0.0,
                    ])->all());
                $collect($this->clientNoteRows($invoices));

                $collect($invoices->filter(fn ($invoice) => (float) $invoice->amount_paid > 0)
                    ->map(fn ($invoice) => [
                        'currency' => strtoupper((string) ($invoice->currency ?: 'INR')),
                        'date' => $invoice->invoice_date,
                        'debit' => 0.0,
                        'credit' => (float) $invoice->amount_paid,
                    ])->all());
            }

            if (Schema::hasTable('cashflow_entries')) {
                $collect($this->clientReceipts([(int) $party->id], null, (string) $party->company_name)
                    ->map(fn ($entry) => [
                        'currency' => strtoupper((string) ($entry->currency ?: 'INR')),
                        'date' => $entry->entry_date,
                        'debit' => (float) $entry->debit_amount,
                        'credit' => (float) $entry->credit_amount,
                    ])->all());
            }
        }

        usort($found, fn ($a, $b) => $a['currency'] <=> $b['currency']);

        return array_values($found);
    }

    /* ------------------------------------------------------------- ageing */

    /**
     * What is still outstanding, by how late it is.
     *
     * A client is aged from each invoice's **due date** against the balance the
     * invoice module keeps (`balance_amount` = total − paid), which is the only
     * figure that knows a part payment. A vendor's bills carry no due date in
     * this schema, so the age is counted from the bill's own date and the block
     * says so rather than inventing terms.
     */
    private function ageing(string $type, int $id, string $currency): ?array
    {
        $items = $type === 'vendor'
            ? $this->vendorAgeing($id, $currency)
            : $this->clientAgeing($id, $currency);

        if ($items === []) {
            return null;
        }

        $buckets = [];
        foreach (array_keys(self::BUCKETS) as $key) {
            $buckets[$key] = ['label' => self::BUCKETS[$key], 'amount' => 0.0, 'count' => 0];
        }

        $total = 0.0;
        foreach ($items as $item) {
            $buckets[$item['bucket']]['amount'] += $item['amount'];
            $buckets[$item['bucket']]['count']++;
            $total += $item['amount'];
        }

        foreach ($buckets as $key => $bucket) {
            $buckets[$key]['amount'] = round($bucket['amount'], 3);
        }

        return [
            'title' => $type === 'vendor' ? 'Bills outstanding, by age' : 'Invoices outstanding, by age',
            'note' => $type === 'vendor'
                ? 'Aged from the bill date — vendor bills do not carry a due date here.'
                : 'Aged from the due date; the amount is the invoice balance after payments.',
            'buckets' => $buckets,
            'total' => round($total, 3),
            'rows' => $items,
        ];
    }

    private function clientAgeing(int $id, string $currency): array
    {
        if (! Schema::hasTable('sales_invoices')) {
            return [];
        }

        $items = [];

        foreach (SalesInvoice::where('client_id', $id)->where('status', '!=', 'cancelled')
            ->notSuperseded()
            ->orderBy('invoice_date')->orderBy('id')->get() as $invoice) {
            if (strtoupper((string) ($invoice->currency ?: 'INR')) !== $currency) {
                continue;
            }

            $balance = $invoice->balanceDue();
            if ($balance <= 0) {
                continue;
            }

            /* Days *past due*: a due date still in the future is not late, so it
               lands in "Not due" with every other invoice that is not late yet. */
            $due = $invoice->due_date ?: $invoice->invoice_date;
            $days = $due && ! $due->isFuture()
                ? (int) $due->copy()->startOfDay()->diffInDays($this->today, false)
                : 0;

            $bucket = $this->bucketFor($days);

            $items[] = [
                'date' => $invoice->invoice_date,
                'due' => $due,
                'reference' => $invoice->invoice_number,
                'particular' => 'Sales invoice',
                'amount' => round($balance, 3),
                'days' => $days,
                'bucket' => $bucket,
                'bucket_label' => self::BUCKETS[$bucket],
            ];
        }

        return $items;
    }

    private function vendorAgeing(int $id, string $currency): array
    {
        if (! Schema::hasTable('vendor_payment_entries')) {
            return [];
        }

        $items = [];
        $ledgerCurrency = strtoupper((string) (Vendor::find($id)?->preferred_currency ?: 'RMB'));

        foreach (VendorPaymentEntry::where('vendor_id', $id)->forPartyStatement()
            ->orderBy('transaction_date')->orderBy('id')->get() as $entry) {
            $entryCurrency = strtoupper((string) ($entry->foreign_currency ?: $ledgerCurrency));
            if ($entryCurrency !== $currency) {
                continue;
            }

            /* A bill is outstanding until somebody marks it paid or reconciled.
               Cancelled rows and payments are not bills. */
            if ($entry->transaction_type === 'debit' || ! in_array($entry->status, ['pending', 'booked'], true)) {
                continue;
            }

            $date = $entry->transaction_date ?: $entry->created_at;
            $days = $date ? (int) $date->copy()->startOfDay()->diffInDays($this->today, false) : 0;
            $bucket = $this->bucketFor($days);

            $items[] = [
                'date' => $date,
                'due' => null,
                'reference' => $entry->invoice_number,
                'particular' => $this->vendorParticular($entry),
                'amount' => round((float) $entry->foreign_amount, 3),
                'days' => max($days, 0),
                'bucket' => $bucket,
                'bucket_label' => self::BUCKETS[$bucket],
            ];
        }

        return $items;
    }

    private function bucketFor(int $days): string
    {
        if ($days <= 0) {
            return 'current';
        }
        if ($days <= 30) {
            return 'd1_30';
        }
        if ($days <= 60) {
            return 'd31_60';
        }
        if ($days <= 90) {
            return 'd61_90';
        }

        return 'd90_plus';
    }

    /* ------------------------------------------------------------ profiles */

    private function partyProfile(string $type, $party): array
    {
        if ($type === 'vendor') {
            return [
                'id' => $party->id,
                'name' => (string) $party->vendor_name,
                'kind' => 'Vendor',
                'code' => $party->vendor_number ?? null,
                'contact_person' => $party->contact_person_name ?? null,
                'email' => $party->contact_person_email ?? null,
                'phone' => $party->contact_person_mobile ?? $party->whatsapp_number ?? null,
                'gstin' => $party->gstin ?? null,
                'tax_id' => $party->tax_id ?? null,
                'country' => $party->country ?? null,
                'currency' => strtoupper((string) ($party->preferred_currency ?: 'INR')),
                'payment_terms' => $party->payment_terms ?? null,
                'address_lines' => array_values(array_filter([
                    $party->address ?? null,
                    trim(implode(', ', array_filter([$party->city ?? null, $party->state ?? null, $party->pincode ?? null]))),
                    $party->country ?? null,
                ])),
            ];
        }

        return [
            'id' => $party->id,
            'name' => (string) $party->company_name,
            'kind' => 'Client',
            'code' => $party->client_number ?? null,
            'contact_person' => $party->account_person_name ?? $party->ceo_name ?? null,
            'email' => $party->account_person_email ?? $party->ceo_email ?? null,
            'phone' => $party->account_person_contact ?? $party->ceo_contact ?? null,
            'gstin' => $party->gstin ?? null,
            'tax_id' => $party->pan ?? null,
            'country' => $party->billing_country ?? null,
            'currency' => strtoupper((string) ($party->preferred_currency ?: 'INR')),
            'payment_terms' => $party->payment_terms ?? null,
            'credit_days' => $party->credit_days ?? null,
            'address_lines' => array_values(array_filter([
                $party->billing_address ?? null,
                trim(implode(', ', array_filter([$party->billing_city ?? null, $party->billing_state ?? null, $party->billing_pincode ?? null]))),
                $party->billing_country ?? null,
            ])),
        ];
    }

    public function periodLabel(?string $from, ?string $to): string
    {
        if ($key = DateRanges::keyOf($from, $to, $this->today)) {
            return DateRanges::LABELS[$key];
        }

        if (! $from && ! $to) {
            return 'All time';
        }

        $fromLabel = $from ? Carbon::parse($from)->format('d M Y') : 'Beginning';
        $toLabel = $to ? Carbon::parse($to)->format('d M Y') : 'Today';

        return $fromLabel.' – '.$toLabel;
    }

    /** What the statement is built from — printed under the table, not guessed at. */
    private function sourceNote(array $statement): string
    {
        if ($statement['party_type'] === 'vendor') {
            if ($statement['uses_vendor_ledger'] && ($statement['uses_cashflow'] ?? false)) {
                return 'Built from the vendor ledger (bills and payments) and the cashflow rows filed against this vendor, in '.$statement['currency'].'.';
            }

            return $statement['uses_vendor_ledger']
                ? 'Built from the vendor currency ledger: bills raised and payments made, in '.$statement['currency'].'.'
                : 'Built from the cashflow ledger for this vendor — no vendor-currency rows filed yet.';
        }

        return 'Built from sales invoices and receipts filed against this client.';
    }
}

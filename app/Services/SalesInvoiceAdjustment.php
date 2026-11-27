<?php

namespace App\Services;

use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesInvoiceNote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Credit/debit notes and returns remain independent, auditable corrections.
 * Sending alone does not lock an invoice; an active GST registration still
 * protects the identity and money represented by its signed portal record.
 */
class SalesInvoiceAdjustment
{
    /**
     * Fields whose change would silently rewrite a tax document after issue.
     * The list deliberately keeps the working fields editable — payment terms,
     * due dates for dunning, notes, attachments, the seller block (which is
     * re-merged from organisation settings on every save) — and locks what a
     * GST document may not change on: identity, taxes, and money.
     */
    protected const MONETARY_FIELDS = [
        'invoice_number' => 'invoice number',
        'invoice_type' => 'invoice type',
        'client_id' => 'client',
        'project_id' => 'project',
        'client_company_name' => 'client name',
        'client_brand_name' => 'client brand',
        'client_email' => 'client email',
        'client_mobile' => 'client phone',
        'seller_company_name' => 'seller name',
        'seller_address' => 'seller address',
        'seller_city' => 'seller city',
        'seller_state' => 'seller state',
        'seller_country' => 'seller country',
        'seller_pincode' => 'seller pincode',
        'seller_gstin' => 'seller GSTIN',
        'seller_pan' => 'seller PAN',
        'seller_email' => 'seller email',
        'seller_mobile' => 'seller phone',
        'billing_address' => 'billing address',
        'billing_city' => 'billing city',
        'billing_state' => 'billing state',
        'billing_country' => 'billing country',
        'billing_pincode' => 'billing pincode',
        'shipping_address' => 'shipping address',
        'shipping_city' => 'shipping city',
        'shipping_state' => 'shipping state',
        'shipping_country' => 'shipping country',
        'shipping_pincode' => 'shipping pincode',
        'client_gstin' => 'client GSTIN',
        'place_of_supply' => 'place of supply',
        'gst_type' => 'GST split',
        'invoice_date' => 'invoice date',
        'currency' => 'currency',
        'exchange_rate' => 'exchange rate',
        'discount_type' => 'discount',
        'discount_value' => 'discount',
        'freight_amount' => 'freight',
        'packing_amount' => 'packing',
        'other_charges' => 'other charges',
        'round_off' => 'round off',
        'auto_round_total' => 'round off mode',
        'amount_paid' => 'the opening payment figure',
    ];

    /** Protect registered IRN facts until the portal cancellation is recorded. */
    public function assertMoneyFieldsUnchanged(SalesInvoice $invoice, array $data, array $items): void
    {
        if (! $this->isLocked($invoice)) {
            return;
        }

        $changed = $this->financialChanges($invoice, $data, $items);
        if (in_array($data['status'] ?? $invoice->status, ['draft', 'cancelled'], true)) $changed[] = 'invoice status';

        if ($changed !== []) {
            $list = implode(', ', array_map('ucfirst', $changed));
            throw ValidationException::withMessages([
                'invoice' => ["This invoice has an active or unconfirmed GST registration — {$list} cannot change. "
                    .'Check the GST portal, cancel any active IRN and record the confirmation before editing these fields.'],
            ]);
        }
    }

    /** Fields which would change the saved GST payload or monetary facts. */
    public function financialChanges(SalesInvoice $invoice, array $data, array $items): array
    {
        $changed = [];
        $numeric = ['client_id', 'project_id', 'exchange_rate', 'discount_value', 'freight_amount',
            'packing_amount', 'other_charges', 'round_off', 'auto_round_total', 'amount_paid'];
        foreach (self::MONETARY_FIELDS as $key => $label) {
            if (! array_key_exists($key, $data)) continue;
            $precision = $key === 'exchange_rate' ? 6 : 3;
            $same = in_array($key, $numeric, true) || $invoice->{$key} instanceof \DateTimeInterface
                ? $this->sameValue($invoice->{$key}, $data[$key], $precision)
                : (string) ($invoice->{$key} ?? '') === (string) ($data[$key] ?? '');
            if (! $same) $changed[] = $label;
        }
        if ($this->itemsChanged($invoice, $items)) $changed[] = 'line items';
        return $changed;
    }

    /** A parked portal payload is no longer safe to acknowledge after an edit. */
    public function invalidatePending(SalesInvoice $invoice, array $data, array $items): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('sales_invoice_e_invoices')) return;
        if ($this->financialChanges($invoice, $data, $items) === []
            && ! in_array($data['status'] ?? $invoice->status, ['draft', 'cancelled'], true)) return;
        $record = $invoice->eInvoice()->lockForUpdate()->first();
        if ($record && $record->status === \App\Models\SalesInvoiceEInvoice::STATUS_PENDING) {
            $record->update(['status' => \App\Models\SalesInvoiceEInvoice::STATUS_FAILED,
                'error' => 'Invoice changed after payload generation. Reconcile any submission made to the GST portal, then generate a fresh payload.']);
        }
    }

    /** Preserve issued documents and translate only their active invoice application. */
    public function prepareNotesForEdit(SalesInvoice $invoice, array $data, ?float $rate): void
    {
        if (! SalesInvoice::notesTableExists()) return;
        $notes = $invoice->adjustments()->orderBy('id')->lockForUpdate()->get();
        if ($notes->isEmpty()) return;
        if (! \Illuminate\Support\Facades\Schema::hasColumn('sales_invoice_notes', 'invoice_snapshot')
            || ! \Illuminate\Support\Facades\Schema::hasColumn('sales_invoice_notes', 'applied_amount')) {
            throw ValidationException::withMessages(['invoice' => 'Run the pending note-history migration before editing an invoice with notes.']);
        }
        $oldCurrency = strtoupper((string) ($invoice->currency ?: 'INR'));
        $newCurrency = strtoupper((string) ($data['currency'] ?? $oldCurrency));
        $currencyChanged = $newCurrency !== $oldCurrency;
        if ($currencyChanged && $notes->contains(fn ($note) => $note->isLive())
            && (! $rate || ! is_finite($rate) || $rate <= 0)) {
            throw ValidationException::withMessages(['payment_reassignment_rate' => 'Enter new-currency units per old-currency unit to reassign the existing note applications.']);
        }
        foreach ($notes as $note) {
            if ($note->invoice_snapshot === null) $note->invoice_snapshot = SalesInvoiceNote::invoiceSnapshot($invoice);
            if ($currencyChanged && $note->isLive()) {
                $current = $note->appliedAmount();
                $converted = round($current * $rate, 3);
                if (! is_finite($converted) || $converted >= 1000000000000000
                    || ($current >= 0.0005 && $converted < 0.001)) {
                    throw ValidationException::withMessages(['payment_reassignment_rate' => 'A note application cannot be represented at this rate. Ask Accounts to reconcile it; nothing was changed.']);
                }
                $note->applied_amount = $converted;
            }
            if ($note->isDirty() && ! $note->save()) throw new \RuntimeException('Note application could not be saved.');
        }
        $invoice->unsetRelation('adjustments');
    }

    /** Local deletion never cancels an active GST registration. */
    public function assertDeletable(SalesInvoice $invoice): void
    {
        if ($this->isLocked($invoice)) {
            throw ValidationException::withMessages([
                'invoice' => ['This invoice has an active or unconfirmed GST registration. Check the GST portal, cancel any active IRN and record the confirmation before deleting the invoice.'],
            ]);
        }
    }

    public function isLocked(SalesInvoice $invoice): bool
    {
        if (! $invoice->exists || ! \Illuminate\Support\Facades\Schema::hasTable('sales_invoice_e_invoices')) return false;

        return (bool) $invoice->eInvoice()->whereIn('status', [\App\Models\SalesInvoiceEInvoice::STATUS_REGISTERED, \App\Models\SalesInvoiceEInvoice::STATUS_SUBMITTING])
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->first();
    }

    /**
     * Issue a credit or debit note against an issued tax invoice.
     *
     * @param  array{note_date?:string, subtotal?:float, amount?:float, reason?:string, restock?:bool|mixed}  $payload
     *
     * @throws ValidationException
     */
    public function issue(SalesInvoice $invoice, string $kind, array $payload): SalesInvoiceNote
    {
        return DB::transaction(function () use ($invoice, $kind, $payload) {
            $invoice = SalesInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            return $this->issueLocked($invoice, $kind, $payload);
        });
    }

    private function issueLocked(SalesInvoice $invoice, string $kind, array $payload): SalesInvoiceNote
    {
        abort_unless(in_array($kind, [SalesInvoiceNote::KIND_CREDIT, SalesInvoiceNote::KIND_DEBIT], true), 404);

        $data = $this->validatedNotePayload($invoice, $payload);

        $subtotal = round((float) $data['subtotal'], 2);
        $taxes = $this->taxSplit($invoice, $subtotal);
        $total = round($subtotal + $taxes['cgst_amount'] + $taxes['sgst_amount'] + $taxes['igst_amount'], 2);

        if ($kind === SalesInvoiceNote::KIND_CREDIT) {
            $this->assertCreditFits($invoice, $total);
        }

        return DB::transaction(function () use ($invoice, $kind, $data, $subtotal, $taxes, $total) {
            $note = SalesInvoiceNote::create([
                'sales_invoice_id' => $invoice->id,
                'number' => $this->makeNoteNumber($invoice, $kind),
                'kind' => $kind,
                'is_return' => false,
                'note_date' => $data['note_date'],
                'reason' => $data['reason'],
                'subtotal' => $subtotal,
                'cgst_amount' => $taxes['cgst_amount'],
                'sgst_amount' => $taxes['sgst_amount'],
                'igst_amount' => $taxes['igst_amount'],
                'total' => $total,
                'created_by' => auth()->id(),
                'status' => SalesInvoiceNote::STATUS_ISSUED,
            ] + $this->noteSnapshotAttributes($invoice));
            $this->syncStoredBalance($note->invoice);

            return $note;
        });
    }

    /**
     * Record a sales return: validate returned quantities against what has
     * already come back, then post the matching credit note in the same
     * transaction — the return document and its money effect must never drift.
     *
     * @param  array{note_date?:string, reason?:string, restock?:bool, lines?:array<int,array{item_id:int,quantity:mixed}>|null}  $payload
     *
     * @throws ValidationException
     */
    public function recordReturn(SalesInvoice $invoice, array $payload): SalesInvoiceNote
    {
        return DB::transaction(function () use ($invoice, $payload) {
            $invoice = SalesInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            return $this->recordReturnLocked($invoice, $payload);
        });
    }

    private function recordReturnLocked(SalesInvoice $invoice, array $payload): SalesInvoiceNote
    {
        abort_if(
            $invoice->invoice_type !== 'tax'
            || $invoice->status === 'draft'
            || $invoice->status === 'cancelled'
            || $invoice->isSuperseded(),
            422
        );

        $data = Validator::make($payload, [
            'note_date' => 'required|date',
            'reason' => 'required|string|max:500',
            'restock' => 'sometimes|boolean',
            'lines' => 'required|array|min:1',
            'lines.*.item_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|min:0.0001',
        ])->validate();

        $invoice->loadMissing('items', 'adjustments');

        $alreadyReturned = $invoice->adjustments->where('is_return', true)
            ->where('status', SalesInvoiceNote::STATUS_ISSUED)
            ->flatMap(fn ($note) => collect($note->lines ?? []))
            ->groupBy('item_id')
            ->map(fn ($rows) => (float) $rows->sum('quantity'));

        $returnLines = [];
        $subtotal = 0.0;
        $seen = [];

        foreach ($data['lines'] as $line) {
            if ((float) $line['quantity'] <= 0) {
                continue;
            }

            $item = $invoice->items->firstWhere('id', (int) $line['item_id']);
            if (! $item) {
                throw ValidationException::withMessages(['lines' => ['Line '.($line['item_id']).' does not belong to this invoice.']]);
            }
            if (isset($seen[$item->id])) {
                throw ValidationException::withMessages(['lines' => ['A line can only be returned once per document.']]);
            }
            $seen[$item->id] = true;

            $returned = (float) ($alreadyReturned[$item->id] ?? 0);
            $remaining = round((float) $item->quantity - $returned, 4);
            $qty = round((float) $line['quantity'], 4);

            if ($qty > $remaining + 0.0001) {
                throw ValidationException::withMessages([
                    'lines' => ["\"{$item->product_name}\": only {$remaining} can still come back ({$returned} already returned of {$item->quantity} invoiced)."],
                ]);
            }

            $amount = round($qty * (float) $item->unit_price, 2);
            $subtotal += $amount;
            $returnLines[] = [
                'item_id' => $item->id,
                'product_name' => $item->product_name,
                'hsn_sac' => $item->hsn_sac,
                'unit' => $item->unit,
                'quantity' => $qty,
                'unit_price' => (float) $item->unit_price,
                'amount' => $amount,
            ];
        }

        if ($returnLines === []) {
            throw ValidationException::withMessages(['lines' => ['Choose at least one line with a quantity above zero.']]);
        }

        $subtotal = round($subtotal, 2);
        $taxes = $this->taxSplit($invoice, $subtotal);
        $total = round($subtotal + $taxes['cgst_amount'] + $taxes['sgst_amount'] + $taxes['igst_amount'], 2);

        $this->assertCreditFits($invoice, $total);

        return DB::transaction(function () use ($invoice, $data, $returnLines, $subtotal, $taxes, $total) {
            $note = SalesInvoiceNote::create([
                'sales_invoice_id' => $invoice->id,
                'number' => $this->makeNoteNumber($invoice, SalesInvoiceNote::KIND_CREDIT),
                'kind' => SalesInvoiceNote::KIND_CREDIT,
                'is_return' => true,
                'restock' => ! empty($data['restock']),
                'lines' => $returnLines,
                'note_date' => $data['note_date'],
                'reason' => $data['reason'],
                'subtotal' => $subtotal,
                'cgst_amount' => $taxes['cgst_amount'],
                'sgst_amount' => $taxes['sgst_amount'],
                'igst_amount' => $taxes['igst_amount'],
                'total' => $total,
                'created_by' => auth()->id(),
                'status' => SalesInvoiceNote::STATUS_ISSUED,
            ] + $this->noteSnapshotAttributes($invoice));
            $this->syncStoredBalance($note->invoice);

            return $note;
        });
    }

    private function noteSnapshotAttributes(SalesInvoice $invoice): array
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('sales_invoice_notes', 'invoice_snapshot')
            ? ['invoice_snapshot' => SalesInvoiceNote::invoiceSnapshot($invoice)] : [];
    }

    /**
     * Cancelling a note is a correction of a correction: the note stays on
     * record with its cancel reason, and its money stops applying.
     *
     * @throws ValidationException
     */
    public function cancel(SalesInvoiceNote $note, ?string $reason): SalesInvoiceNote
    {
        Validator::make(
            ['cancel_reason' => $reason],
            ['cancel_reason' => 'required|string|max:500'],
            ['cancel_reason.required' => 'Cancelling a note without saying why just makes the trail lie twice.']
        )->validate();

        abort_unless($note->isLive(), 422);

        return DB::transaction(function () use ($note, $reason) {
            SalesInvoice::whereKey($note->sales_invoice_id)->lockForUpdate()->firstOrFail();
            $note = SalesInvoiceNote::whereKey($note->id)->lockForUpdate()->firstOrFail();
            abort_unless($note->isLive(), 422);
            $note->forceFill([
                'status' => SalesInvoiceNote::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ])->save();
            $this->syncStoredBalance($note->invoice);

            return $note->fresh();
        });
    }

    /**
     * `balance_amount` is the stored copy other ledgers read; when a note
     * changes what is owed, write the copy from the same money rule — the
     * controller's refreshInvoiceMoney does exactly this on receipts.
     */
    public function syncStoredBalance(SalesInvoice $invoice): void
    {
        $invoice->unsetRelation('payments');
        $invoice->unsetRelation('adjustments')->refresh();

        $balance = $invoice->balanceDue();

        if (abs((float) $invoice->balance_amount - $balance) > 0.001) {
            $invoice->forceFill(['balance_amount' => $balance])->saveQuietly();
        }
    }

    /**
     * MP/CN/26-27/001 — financial year runs April–March, matching the invoice
     * numbering on the parent document.
     */
    protected function makeNoteNumber(SalesInvoice $invoice, string $kind): string
    {
        $date = now();
        $year = ((int) $date->format('Y')) % 100;
        $fy = $date->format('n') >= 4
            ? sprintf('%02d-%02d', $year, $year + 1)
            : sprintf('%02d-%02d', $year - 1, $year);

        $prefix = $kind === SalesInvoiceNote::KIND_CREDIT ? 'MP/CN' : 'MP/DN';
        $base = "{$prefix}/{$fy}/";
        $next = SalesInvoiceNote::query()
            ->where('number', 'like', $base.'%')
            ->count() + 1;

        do {
            $number = $base.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
            $next++;
        } while (SalesInvoiceNote::where('number', $number)->exists());

        return $number;
    }

    /** Taxes on a note follow the parent invoice's split, pro-rated to the amount. */
    protected function taxSplit(SalesInvoice $invoice, float $subtotal): array
    {
        $base = (float) $invoice->subtotal;
        if ($base <= 0 || $subtotal <= 0) {
            return ['cgst_amount' => 0.0, 'sgst_amount' => 0.0, 'igst_amount' => 0.0, 'total_tax' => 0.0];
        }

        $share = min($subtotal / $base, 1.0);

        return [
            'cgst_amount' => round((float) $invoice->cgst_amount * $share, 2),
            'sgst_amount' => round((float) $invoice->sgst_amount * $share, 2),
            'igst_amount' => round((float) $invoice->igst_amount * $share, 2),
            'total_tax' => round(((float) $invoice->cgst_amount + (float) $invoice->sgst_amount + (float) $invoice->igst_amount) * $share, 2),
        ];
    }

    protected function validatedNotePayload(SalesInvoice $invoice, array $payload): array
    {
        /* Corrections belong to issued tax documents only: nothing to correct
           on a draft (edit it), a proforma (convert or edit it), a superseded
           PI (its money moved), or a cancelled invoice (it no longer exists
           for tax). */
        abort_if(
            $invoice->invoice_type !== 'tax'
            || $invoice->status === 'draft'
            || $invoice->status === 'cancelled'
            || $invoice->isSuperseded(),
            422
        );

        return Validator::make($payload, [
            'note_date' => 'required|date',
            'subtotal' => 'required|numeric|min:0.01|max:100000000',
            'reason' => 'required|string|max:500',
        ], [
            'subtotal.min' => 'An adjustment needs a positive amount — a zero note records nothing.',
        ])->validate();
    }

    /** You cannot credit more than the document is currently worth. */
    protected function assertCreditFits(SalesInvoice $invoice, float $creditTotal): void
    {
        $invoice->loadMissing('adjustments');
        $payable = $invoice->payableTotal();

        if ($creditTotal > $payable + 0.01) {
            throw ValidationException::withMessages([
                'subtotal' => ['The credit exceeds what this invoice is still worth ('
                    .\App\Helpers\CommonHelper::amount($payable, $invoice->currency)
                    .'). Cancel a previous note first if the earlier credit was wrong.'],
            ]);
        }
    }

    /** Loose equality for money and dates: 2dp and the calendar day. */
    protected function sameValue($current, $incoming, int $precision = 2): bool
    {
        /* Money columns read null on older rows and 0 / "" from forms; to the
           office they are all "no money". Comparing literally would lock the
           user out of their own document by an artefact of storage. */
        if (($current === null || is_numeric($current)) && ($incoming === null || is_numeric($incoming))
            && ($current !== null || $incoming !== null)) {
            return round((float) ($current ?? 0), $precision) === round((float) ($incoming ?? 0), $precision);
        }

        /* A `date` cast arrives as Carbon; the form sends "Y-m-d". */
        if ($current instanceof \DateTimeInterface) {
            return $incoming !== null
                && \Illuminate\Support\Carbon::parse($current)->toDateString()
                === substr((string) $incoming, 0, 10);
        }

        if ($incoming instanceof \DateTimeInterface) {
            return $this->sameValue($incoming, $current, $precision);
        }

        return (string) ($current ?? '') === (string) ($incoming ?? '');
    }

    /** Compare the same defaults the writer applies; order is part of the payload. */
    protected function itemsChanged(SalesInvoice $invoice, array $incoming): bool
    {
        $rows = collect($incoming)->filter(fn ($row) => filled($row['product_name'] ?? null) || filled($row['product_id'] ?? null))->values();
        $keys = ['product_id', 'product_name', 'description', 'quantity', 'unit', 'unit_price', 'hsn_sac', 'discount_percent', 'gst_percent'];
        $defaults = ['quantity' => 1, 'unit' => 'pcs', 'unit_price' => 0, 'discount_percent' => 0,
            'gst_percent' => $invoice->isCash() ? 0 : 18];
        $shape = function ($row, bool $database) use ($keys, $defaults) {
            $out = [];
            foreach ($keys as $key) {
                $value = $database ? $row->{$key} : ($row[$key] ?? ($defaults[$key] ?? null));
                $precision = $key === 'quantity' ? 4 : ($key === 'unit_price' ? 3 : 2);
                $numeric = ['product_id', 'quantity', 'unit_price', 'discount_percent', 'gst_percent'];
                $out[$key] = in_array($key, $numeric, true)
                    ? round((float) ($value ?? 0), $precision) : (string) ($value ?? '');
            }
            return $out;
        };
        return $invoice->items->map(fn (SalesInvoiceItem $item) => $shape($item, true))->values()->all()
            !== $rows->map(fn ($row) => $shape($row, false))->all();
    }

}

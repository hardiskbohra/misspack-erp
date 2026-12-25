<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CashflowEntry extends Model
{
    use HasFactory;

    // Transient source identity on a cloned published-project receipt, not DB columns.
    public ?int $projectReceiptAllocationId = null;
    public ?int $projectReceiptSalesInvoiceId = null;

    protected $fillable = [
        'entry_date', 'particular', 'invoice_bill_number', 'bank_reference_number', 'transaction_type','project_id','sales_invoice_id',
        'credit_amount', 'debit_amount', 'balance', 'currency', 'account_id', 'category_id',
        'accounting_status', 'payment_mode', 'client_id', 'vendor_id', 'employee_id', 'office_service_id', 'expense_head',
        'related_party_type', 'related_party_name', 'notes', 'created_by',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'credit_amount' => \App\Casts\DecimalUpToThree::class,
        'debit_amount' => \App\Casts\DecimalUpToThree::class,
        'balance' => \App\Casts\DecimalUpToThree::class,
    ];

    protected static function booted(): void
    {
        static::deleting(function (CashflowEntry $entry) {
            $entry->assertInvoiceReversalUnchanged();
            if (Schema::hasTable('cashflow_allocations')) {
                $entry->allocations()->delete();
            }
        });
        static::updating(function (CashflowEntry $entry) {
            if ($entry->isDirty(['credit_amount', 'debit_amount', 'transaction_type', 'currency', 'account_id', 'client_id',
                'project_id', 'sales_invoice_id', 'related_party_type', 'related_party_name', 'notes', 'invoice_bill_number',
                'entry_date', 'category_id', 'payment_mode', 'bank_reference_number', 'accounting_status'])) {
                $entry->assertInvoiceReversalUnchanged();
            }
        });
    }

    public function account()
    {
        return $this->belongsTo(CashflowAccount::class, 'account_id');
    }

    public function category()
    {
        return $this->belongsTo(CashflowCategory::class, 'category_id');
    }

    /**
     * The bills and slips filed against this entry. An entry with none is
     * what the ledger's "Missing documents" indicator counts.
     */
    public function attachments()
    {
        return $this->hasMany(CashflowAttachment::class, 'cashflow_entry_id');
    }

    /** Monetary slices linked to projects and sales/purchase documents. */
    public function allocations()
    {
        return $this->hasMany(CashflowAllocation::class, 'cashflow_entry_id')->orderBy('id');
    }

    /**
     * SQL shared by customer-money readers, including invoice aggregates.
     * The client/project tags on an operational mirror provide context, not
     * ownership of a customer receipt or refund. Keep the real bank/vendor
     * entry untouched and omit it only from customer financial views.
     */
    public static function customerMoneyConditionSql(): string
    {
        $conditions = [];
        foreach (['shipment_costs', 'vendor_payment_entries'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'cashflow_entry_id')) {
                $conditions[] = 'not exists (select 1 from '.$table.' where '.$table.'.cashflow_entry_id = cashflow_entries.id)';
            }
        }

        return $conditions ? '('.implode(' and ', $conditions).')' : '1 = 1';
    }

    public function scopeCustomerMoney(Builder $query): Builder
    {
        return $query->whereRaw(static::customerMoneyConditionSql());
    }

    /** A vendor payment or shipment-cost mirror is expenditure, not a customer receipt/refund. */
    public function isOperationalExpenseMirror(): bool
    {
        if (! $this->exists) return false;
        foreach (['shipment_costs', 'vendor_payment_entries'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'cashflow_entry_id')
                && \Illuminate\Support\Facades\DB::table($table)->where('cashflow_entry_id', $this->id)->exists()) {
                return true;
            }
        }
        return false;
    }

    /** Amount already reversed on account of deleted invoices, in bank currency. */
    public function invoiceReversedAmount(): float
    {
        if (! $this->exists || ! Schema::hasTable('invoice_payment_reversals')) return 0.0;
        return round((float) \Illuminate\Support\Facades\DB::table('invoice_payment_reversals')
            ->where('original_entry_id', $this->id)->sum('amount'), 3);
    }

    public function isInvoiceReversal(): bool
    {
        return $this->exists && Schema::hasTable('invoice_payment_reversals')
            && \Illuminate\Support\Facades\DB::table('invoice_payment_reversals')->where('reversal_entry_id', $this->id)->exists();
    }

    public function assertInvoiceReversalUnchanged(): void
    {
        if ($this->isInvoiceReversal() || $this->invoiceReversedAmount() > 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'entry' => 'This entry is part of an invoice deletion reversal. Its money and history cannot be edited or deleted.',
            ]);
        }
    }

    public function allocatedAmount(): float
    {
        if ($this->isInvoiceReversal()) return $this->amountMoved();
        $total = $this->relationLoaded('allocations')
            ? $this->allocations->sum('amount')
            : $this->allocations()->sum('amount');

        return round((float) $total + $this->invoiceReversedAmount(), 3);
    }

    public function unallocatedAmount(): float
    {
        return round(max($this->amountMoved() - $this->allocatedAmount(), 0), 3);
    }

    /**
     * The recurring date this entry was posted from, if it was.
     *
     * One-way and optional: an entry written by hand has none, and a recurring
     * entry reads back through it to the rule and its ask. The link lives on the
     * occurrence rather than a column here, so nothing on the ledger has to be
     * kept in step with a rule.
     */
    public function recurrenceOccurrence()
    {
        return $this->hasOne(CashflowRecurrenceOccurrence::class, 'cashflow_entry_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function client()
    {
        return $this->belongsTo(\App\Models\Client::class, 'client_id');
    }

    /**
     * The employee this entry is about — a real link, not the name typed into
     * the box (see the 2026_10_03_020000 migration: the old text is kept, so an
     * entry that named somebody the users table does not know still reads).
     */
    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    /**
     * Whose money this is, decided once: the linked party if there is one, else
     * the name written on the entry, else the expense head. Every screen that
     * prints a party prints this.
     */
    public function partyLabel(): string
    {
        return (string) ($this->client?->company_name
            ?? $this->vendor?->vendor_name
            ?? $this->employee?->name
            ?? $this->officeService?->name
            ?? $this->related_party_name
            ?? $this->expense_head
            ?? '');
    }

    public function vendor()
    {
        return $this->belongsTo(\App\Models\Vendor::class, 'vendor_id');
    }

    public function officeService()
    {
        return $this->belongsTo(OfficeService::class, 'office_service_id');
    }

    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        return $query->when($search, function (Builder $q) use ($search) {
            $q->where(function (Builder $nested) use ($search) {
                $nested->where('particular', 'like', "%{$search}%")
                    ->orWhere('invoice_bill_number', 'like', "%{$search}%")
                    ->orWhere('bank_reference_number', 'like', "%{$search}%")
                    ->orWhere('related_party_name', 'like', "%{$search}%")
                    ->orWhere('expense_head', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");

                /* and the employee the entry is linked to, whose name is not on
                   the row: searching "Ramesh" has to find the payment that was
                   filed against him by id */
                if (class_exists(User::class) && Schema::hasColumn('cashflow_entries', 'employee_id')) {
                    $nested->orWhereHas('employee', fn (Builder $employee) => $employee->where('name', 'like', "%{$search}%"));
                }
            });
        });
    }

    public function amount(): float
    {
        return (float) ($this->transaction_type === 'credit' ? $this->credit_amount : $this->debit_amount);
    }
    
    public function project()
    {
        return $this->belongsTo(\App\Models\Project::class, 'project_id');
    }
    
    public function salesInvoice()
    {
        return $this->belongsTo(\App\Models\SalesInvoice::class, 'sales_invoice_id');
    }

    public function statusLabel(): string
    {
        return self::accountingStatusOptions()[$this->accounting_status] ?? Str::headline($this->accounting_status);
    }

    /**
     * Which way the money went, decided once.
     *
     * The ledger is the company's own cash book: `transaction_type` picks the
     * column that holds the money (the form writes `credit_amount` for a credit
     * and `debit_amount` for a debit), so a credit is money *in* and a debit is
     * money *out*. Everything that asks "what did this entry do" asks here.
     */
    public function isMoneyOut(): bool
    {
        return $this->transaction_type !== 'credit';
    }

    /** The entries where money left the company. */
    public function scopeMoneyOut(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereNull('transaction_type')->orWhere('transaction_type', 'debit');
        });
    }

    /** The entries where money came in. */
    public function scopeMoneyIn(Builder $query): Builder
    {
        return $query->where('transaction_type', 'credit');
    }

    /** How much money this entry moved, whichever column holds it. */
    public function amountMoved(): float
    {
        return round((float) ($this->isMoneyOut()
            ? $this->debit_amount
            : $this->credit_amount), 3);
    }

    public function isCashAccount(): bool
    {
        return ($this->account?->account_type ?? '') === 'cash';
    }

    public function voucherKind(): string
    {
        if (! $this->isMoneyOut()) {
            return 'receipt';
        }

        return $this->isCashAccount() ? 'cash' : 'payment';
    }

    public function voucherTitle(): string
    {
        return match ($this->voucherKind()) {
            'cash' => 'Cash voucher',
            'receipt' => 'Receipt voucher',
            default => 'Payment voucher',
        };
    }

    public function voucherNumber(): string
    {
        $prefix = match ($this->voucherKind()) {
            'cash' => 'CV',
            'receipt' => 'RV',
            default => 'PV',
        };

        return $prefix.'-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /**
     * What this entry did for the person named on it: positive when the company
     * paid money out to them, negative when money came back from them.
     */
    public function signedAmount(): float
    {
        return $this->isMoneyOut() ? $this->amountMoved() : -$this->amountMoved();
    }

    /**
     * The signed amount as it reads on a page, in the entry's own currency.
     * One place decides how the minus is drawn, so the office's record and the
     * employee's own pages cannot print the same movement two different ways.
     */
    public function signedAmountLabel(): string
    {
        $amount = \App\Helpers\CommonHelper::amount(abs($this->signedAmount()), $this->currency ?: 'INR');

        return $this->signedAmount() < 0 ? '−'.$amount : $amount;
    }

    public static function transactionTypeOptions(): array
    {
        return ['credit' => 'Credit', 'debit' => 'Debit'];
    }

    public static function accountingStatusOptions(): array
    {
        return [
            'pending' => 'Pending',
            'booked' => 'Booked',
            'reconciled' => 'Reconciled',
            'disputed' => 'Disputed',
            'ignored' => 'Ignored',
        ];
    }

    /**
     * Map any module's payment-mode key onto this module's vocabulary.
     *
     * Every writer of cashflow entries (vendor payments, shipment costs, and
     * whatever comes next) funnels through here, so a payment always shows how
     * it moved instead of silently losing the mode.
     */
    public static function normalisePaymentMode(?string $mode): ?string
    {
        $mode = $mode !== null ? strtolower(trim($mode)) : '';

        if ($mode === '') {
            return null;
        }

        $aliases = [
            'bank_transfer' => 'neft',
            'bank' => 'neft',
            'wire' => 'rtgs',
            'tt' => 'rtgs',
            'adjustment' => null, // book entry, not a bank movement
        ];

        if (array_key_exists($mode, $aliases)) {
            return $aliases[$mode];
        }

        return array_key_exists($mode, self::paymentModeOptions()) ? $mode : 'other';
    }

    public static function paymentModeOptions(): array
    {
        return [
            'neft' => 'NEFT',
            'rtgs' => 'RTGS',
            'imps' => 'IMPS',
            'upi' => 'UPI',
            'cash' => 'Cash',
            'cheque' => 'Cheque',
            'card' => 'Card',
            'other' => 'Other',
        ];
    }

    public static function relatedPartyOptions(): array
    {
        return [
            'client' => 'Client',
            'vendor' => 'Vendor',
            'expense' => 'Cash Expense',
            'owner' => 'Owner / Capital',
            'employee' => 'Employee',
            'office_service' => 'Office service',
            'other' => 'Other',
        ];
    }

    /**
     * Which column holds the link for each party type.
     *
     * The type is a label; the link is the fact. A client's statement is built
     * from `client_id` (`PartyStatement` reads the column, never the label), so
     * an entry linked to a client but labelled "Other" is on the client's
     * statement while the ledger filter for "Client" does not find it. The two
     * have to agree, and this is where that is decided.
     */
    public static function partyLinkColumns(): array
    {
        return [
            'client' => 'client_id',
            'vendor' => 'vendor_id',
            'employee' => 'employee_id',
            'office_service' => 'office_service_id',
        ];
    }

    /**
     * Make the label agree with the link.
     *
     *   - nothing linked: the chosen type stands (a cash expense, an owner
     *     drawing, a name typed in by hand);
     *   - the chosen type is one of the links that is set: fine, leave it;
     *   - otherwise the link wins, first match in `partyLinkColumns()` order —
     *     a payment to a client is a client entry even if the selector was left
     *     on its first option.
     */
    public static function alignPartyType(array $data): array
    {
        $linked = [];

        foreach (static::partyLinkColumns() as $party => $column) {
            if (! empty($data[$column])) {
                $linked[$party] = $column;
            }
        }

        if ($linked === []) {
            return $data;
        }

        $chosen = $data['related_party_type'] ?? null;

        if (is_string($chosen) && array_key_exists($chosen, $linked)) {
            return $data;
        }

        $data['related_party_type'] = array_key_first($linked);

        return $data;
    }

    /**
     * Which party type the Quick Entry dialog opens on.
     *
     * The selector is drawn from the office's own master list, and a `<select>`
     * with nothing marked `selected` shows its **first** option — so the default
     * has to be that list's first key. A name hard-coded here would put a picker
     * on screen that the selector above it disagrees with, which is the whole
     * failure this change is about. A type the form came back with is kept when
     * the list still offers it: the office may have retired one between the two
     * requests.
     *
     * `mixed`, because `old()` reads whatever the last request posted — an
     * array included — and a hand-made request must not be able to name the
     * field that is on screen.
     */
    public static function partyTypeFor(mixed $chosen, array $options): string
    {
        $keys = array_keys($options);

        if (is_string($chosen) && in_array($chosen, $keys, true)) {
            return $chosen;
        }

        return (string) ($keys[0] ?? '');
    }

    public static function currencyOptions(): array
    {
        return ['INR' => 'INR', 'USD' => 'USD', 'RMB' => 'RMB'];
    }
}

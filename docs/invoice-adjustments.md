# Invoice adjustments — the state machine, credit notes, debit notes, returns

Sent status alone no longer locks an invoice. See [sent invoice edit and delete](testing/sent-invoice-edit-delete.md) for the decisions and verification.

## The rule

Sent invoices may be edited or permanently deleted, subject to normal permissions and validation. An active GST IRN (or an unconfirmed gateway submission) protects its legal identity and monetary fields and prevents deletion until cancellation is confirmed. The manual cancellation action records an operator's confirmation of an external portal action; it does not itself contact or cancel the GST registration.

Standalone invoice deletion posts labelled ERP offsets for linked payment portions; these change book balances and are not bank refunds. Deleting a converted invoice instead reverses its conversion and returns its value and receipt applications to the source PI. Deleting the source PI detaches surviving invoices. Audit evidence of notes, sends and attachments is retained, while deleted notes no longer affect active balances.

When invoice currency changes, existing payment and note applications require an explicit new-currency-per-old-currency rate. Original bank amounts and issued note amounts do not change; note printouts retain their original invoice identity and currency. A note's current application is separate from its issued document.

## Corrections are documents: credit and debit notes

A correction _to an issued invoice_ is a new document that chains onto it:

| | Credit note | Debit note |
|---|---|---|
| Trade term | what the client owes ↓ | what the client owes ↑ |
| Number | `MP/CN/{FY}/NNN` | `MP/DN/{FY}/NNN` |
| Tax | invoice's split, pro-rated | invoice's split, pro-rated |
| Cap | cumulative credits ≤ what the invoice is still worth | — |
| Required | date, amount, **reason** | date, amount, **reason** |

Financial years run April–March, numbered per kind, exactly like the invoices
themselves (`SalesInvoiceAdjustment::makeNoteNumber`).

Notes are **immutable once issued**. A wrong note is cancelled with its own reason; when its parent is permanently deleted, its record and evidence are retained in the audit snapshot instead of continuing to affect balances.

`SalesInvoice::payableTotal()` is what the client actually owes:
`receivableTotal() − live credits + live debits` (floored at zero). Everything
that asks "what is still owed" reads it:

- `balanceDue()`, `advanceAmount()`, `paymentState()` — so a fully credited
  invoice stops chasing money, and receipts already in hand become advance.
- The listing's outstanding/overdue tiles, the payment filter's
  unpaid/partial/paid buckets and CSV exports: same rule in SQL
  (`SalesInvoice::payableSql()` = receivable − applied credits + applied debits), so the row, the tile, and the export cannot disagree.
  Issuing or cancelling a note does not rewrite receipts (`receivedSql()`) — what was paid was paid.
- The stored `balance_amount` copy other ledgers read (party statement etc.)
  is re-synced after every note issue/cancel
  (`SalesInvoiceAdjustment::syncStoredBalance`).

## Returns

A sales return is **one flow**: the return document and its credit note are the
same record (`is_return = 1`), created in one transaction:

- line-by-line quantities capped at _invoiced − already returned_ (returns
  accumulate so double-returning is impossible);
- per-line valuation at the invoice's own rates, tax pro-rated;
- `restock` flag marks that the goods went back into stock — the hook the
  inventory ledger (audit P0 next-up) will consume when it exists;
- the resulting credit nets into the receivable like any credit note.

Every note prints as a document on the invoice letterhead
(`sales-invoice-notes.print`, `resources/views/sales_invoices/notes/print.blade.php`)
and cancelled notes print with a CANCELLED stamp.

## Where to look in code

| Piece | File |
|---|---|
| Lock rules + issue/return/cancel + numbering | `app/Services/SalesInvoiceAdjustment.php` |
| Note record | `app/Models/SalesInvoiceNote.php`, table `sales_invoice_notes` |
| Money integration | `app/Models/SalesInvoice.php` (`notes()`, `payableTotal()`, `PAYABLE_TOTAL_SQL`) |
| Endpoints | `app/Http/Controllers/SalesInvoiceNoteController.php`, routes `sales-invoices.notes.store`, `sales-invoices.returns.store`, `sales-invoice-notes.cancel`, `sales-invoice-notes.print` |
| UI | record page card _Adjustments & returns_ + three dialogs (`partials/adjustments-card.blade.php`, `partials/adjustments-modals.blade.php`) |
| Tests | `tests/Feature/InvoiceAdjustmentTest.php` (IT-SALES-022…030) |

## What this defers (deliberately)

- **Inventory movement rows for restock.** The flag is stored; the stock-ledger
  consumption belongs to the inventory MVP so there is exactly one stock
  writer.
- **E-invoice IRN cancellation mirroring.** E-way-bill/IRN cancellation stays
  its own surface (`SalesInvoiceEInvoiceController`); GST cancellation _with
  reason on the invoice itself_ arrives with the "cancel tax invoice" admin
  flow, which is the next tranche of §3.5.
- **GST export rows for notes** (GSTR-1 CDNUR etc.). The listing exports keep
  netting via `PAYABLE_TOTAL_SQL`; statutory note tables are a reporting
  tranche.

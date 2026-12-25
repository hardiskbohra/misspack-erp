# Invoice management

What the module does, and the handful of rules that decide what the numbers mean.
Read this before changing anything under `app/Http/Controllers/SalesInvoiceController.php`,
`app/Services/SalesInvoiceFilters.php`, `app/Models/SalesInvoice.php` or the three
`resources/views/sales_invoices/` screens — `tools/checks/invoices-check.cjs` holds
every rule below.

## Three separate workspaces

The office navigation has separate **Proforma Invoices**, **Cash Invoices** and
**Tax Invoices** entries. Each has its own fixed-type list and form routes, while
all three continue to use the same `sales_invoices` records, detail composition
and controller. Proforma records remain the place to start a conversion: the existing
cash conversion and tax conversion actions, amount calculations, receipt transfers
and reversal behavior are unchanged. The older all-invoices route stays available
for project/client links and existing integrations.

## The money is one rule

An invoice's received figure is **not** a column the office maintains by hand. It is:

```
opening received  +  direct net receipts  +  allocated document-currency receipts
```

- `sales_invoices.amount_paid` is the **opening** figure — money that arrived before
  (or outside) the ledger, typed on the invoice form. The form labels it *Opening
  received* and says what it is.
- Customer `cashflow_entries` linked directly or by allocation supply the receipts
  and refunds. Shipment-cost and vendor-payment mirrors are operational money, not
  customer receipts, even when older rows retain invoice or client links. They stay
  on the bank/vendor ledger and are excluded from customer financial views.
- `SalesInvoice::receivedSql()` is the SQL expression of the same sum, for the queries
  that must not hydrate a row per invoice (the figures, the CSV and the payment
  filter).
- `SalesInvoice::receivedAmount()` computes it on a loaded model;
  `scopeWithReceived()` adds it as `received_credit` / `received_debit` for a list;
  `balanceDue()` is `payableTotal() − receivedAmount()`, floored at zero.
- `balance_amount` is **written from** `receivedAmount()` (`refreshInvoiceMoney()`),
  never the other way round. Statement ageing reads `balanceDue()` too, so a later
  allocation change cannot leave it reading an obsolete stored balance.

Two consequences the list leans on:

- the payment filter asks the money, not a stored word: *Nothing received* is
  `receivedAmount() ≤ 0.01` (including allocations) — an invoice marked `paid` a year ago
  whose receipt was deleted is not paid;
- `amount_paid` is never double counted. A receipt recorded from *Record payment*
  lives in the ledger only.

`cashflow_entries.sales_invoice_id` arrives in its own migration with an index and no
foreign key, because the ledger predates the invoice module and the table may not
exist at all on an old install. Guard it (`Schema::hasTable`) wherever it is read.

## Rounding a new invoice

New INR proforma and tax invoices default to **automatic whole-rupee rounding**
after discounts, GST and charges. Half a rupee rounds up: ₹100.49 → ₹100.00
(`round_off` −₹0.49), ₹100.50 → ₹101.00 (`round_off` +₹0.50). The office can
uncheck the option and enter its own signed adjustment; auto mode recomputes on
subsequent draft edits. The server, not the browser preview, is authoritative.

`auto_round_total` is stored per invoice and defaults **off** in the migration so
legacy records and their manual adjustments do not change. An older caller that
creates an invoice with a non-zero `round_off` and no mode is treated as manual;
an explicit mode takes precedence. Cash invoices and USD/RMB invoices never auto
round. On a type or currency change, a computed INR adjustment is not carried
into the newly ineligible invoice as a manual adjustment. An active or unconfirmed
GST registration protects monetary fields until confirmed cancellation or reconciliation;
sent status alone does not lock them.

Converting a proforma to tax or cash continues the existing claim and never
re-rounds: the exact amount and outstanding balance, including paise, survive.
Duplicating an eligible invoice is a new draft, so it discards the old adjustment
and calculates a fresh automatic one. The migration refuses to roll back while
any invoice uses auto mode; stop invoice writes and follow the rollback notes in
[the acceptance and verification record](testing/invoice-auto-rounding.md).

## One question, one query

The listing asks three questions — the tiles, the footer, and the rows — and each gets
a builder of its own:

```php
$figures  = $this->filteredQuery($filters)->reorder()->selectRaw(...)->first();
$totals   = $this->filteredQuery($filters)->reorder()->selectRaw(...)->first();
$invoices = $this->filteredQuery($filters)->withReceived()->withCount('payments')
    ->withReminders()->latest('invoice_date')->paginate(25);
```

That is not tidiness. `withCount` / `withSum` / `withMax` do not only add eager loads:
they write `sales_invoices.*` **and one correlated subquery per aggregate into the
column list**, and `selectRaw` / `select` *append* to a column list (only a plain
`sum()` replaces it). Appending an aggregate to those columns is an aggregate select
sitting beside non-aggregated columns with no `GROUP BY`, and MySQL answers that with
`1140 … incompatible with sql_mode=only_full_group_by` — the mode the office's host
runs with. A builder with no columns of its own takes one aggregate select cleanly.

`tools/checks/invoices-check.cjs` holds both halves of the rule: no statement may carry
`withCount`/`withSum`/`withMax` **and** a `select`/`selectRaw`, and the tiles and the
footer must be `filteredQuery($filters)->reorder()->selectRaw(...)` — a query of their
own, never the builder the page was loaded from.

## How late it is

One vocabulary, on the model: `ageingBuckets()` — `current`, `1_30`, `31_60`,
`61_90`, `90_plus`, with the filter's labels next to them. A row's bucket comes from
`ageingBucket()`; `isOverdue()` is `balanceDue() > 0.01` and the due date in the past,
and it is **false** for a draft or a cancelled invoice (the office has already decided
about those). The row badge, drawer filter, figures and CSV all use these — a
second spelling is how the list and the statement started disagreeing.

Every date these methods are handed — and the one `lastRemindedAt()` hands back — is a
`\DateTimeInterface`, never a Carbon interface. `?CarbonInterface` reads stricter and is a
trap: `Illuminate\Support\Carbon\CarbonInterface` names nothing Laravel ships, a hint
nothing implements accepts `null` without a murmur and rejects every real date, so the 500
waits quietly until the first caller passes one. Carbon, CarbonImmutable, DateTime and Date
all satisfy `\DateTimeInterface`, it needs no import, and no framework upgrade can move it.

## What the state chip says

`SalesInvoice::stateKey()` / `stateLabel()`. The chip is about the **money**:

| The invoice | The chip |
| --- | --- |
| `draft` / `cancelled` | Draft / Cancelled — the office's word stands |
| past its due date with money owed | Overdue |
| fully received | Paid |
| partly received | Partly paid |
| sent / accepted | Accepted, else Awaiting payment |

`statusOptions()` on the model still carries the stored vocabulary; the chip is
derived, so an invoice that has been paid does not also read "Overdue" because
nobody clicked a word a month ago.

## The listing

`resources/views/sales_invoices/index.blade.php` uses the shared list shell, with
search and filter actions in the page header and secondary criteria in a GET
drawer. Search stays visible; the applied-filter summary makes each selected
criterion removable. The module stylesheet does not redefine the shared list
chrome — see **The sheet** below.

Capability, all from the listing:

- **filters without quick links or count queries** — invoice type, status, client,
  project, currency, GST type, portal state, payment, ageing, chase and both date
  ranges are selected in the drawer. Search and its filter trigger stay in the
  page header. The summary names active filters and removes one criterion at
  a time while preserving the rest;
- **filters** — search, type, status, client, project, payment, ageing, invoice date
  range, due date range, portal state (`SalesInvoiceFilters::DEFAULTS`);
- **figures** — invoiced / received / outstanding / overdue for the *filtered* set, one
  `selectRaw` aggregate, plus a module-wide draft count. Never a loop over the fetched
  page;
- clickable rows, one row menu of real routes (View · Edit ·
  Record payment · Print · Copy client link · Mark sent · Hide/Show in portal ·
  Convert to tax invoice · Duplicate as draft · Delete);
- **CSV export** of the same rows, honouring every filter, with a BOM so Excel reads
  the rupee signs.

A filter with an unknown value **widens** the list rather than narrowing it to
nothing: a filter that fails is not a question, and showing everything is the honest
answer to a question nobody asked.

## The record screen

`resources/views/sales_invoices/show.blade.php` is the shared record composition,
the same one the shipment, employee and user record pages wear:

    .master-card.master-header        the number, the state chips, the actions
    .master-stats > .master-stat--flat five figures: total, received, GST,
                                      balance, due date
    .master-card.master-section       the line items, at the page's full width
    .master-grid.is-even              billing | summary, payments | chase,
                                      terms & notes | files

Four rules hold it together:

- **no fork.** The page wears the shared classes and the module sheet defines
  no `master-*`; the only classes it adds are its own (`.si-show`, the money
  column, a receipt row, a file row, a chase row, a note). Guarded by
  `tools/checks/invoices-check.cjs`.
- **the money is the model's.** `receivedAmount()` and `balanceDue()` are read
  once, at the top; the receipt rows print the ledger lines they came from, so
  the page cannot add up a second balance. A debit against the invoice prints as
  a refund, because the direction comes from the entry.
- **an empty card explains itself.** `.master-empty-state` — an icon, a
  sentence, the button that fills it. Never `.master-empty`, which is the
  listing-level empty, and never a bare dash: a fact the office has not filled
  in says *Not on file*, and an address is built from the parts that exist
  rather than joined with commas over the empty ones.
- **the spacing is the shell's.** `master-list.css` spaces every pair of blocks
  on a page, including two grids stacked (`grid + grid`) — the record page's
  grid rows were flush against each other until it did. A module does not space
  its own page, and no page carries an inline margin.

The file row's icon and size come from `SalesInvoiceAttachment::icon()` and
`sizeLabel()` — the same reading the ledger's attachments use, so no view has to
guess an icon from a file name.

## Recording a receipt

*Record payment* on a row (or on the record page) posts to
`sales-invoices.payments.store`. In one transaction it writes a **credit
`CashflowEntry`** linked to the invoice (client, date, amount, payment mode, reference,
narration) and refreshes `balance_amount` from the new total. The ledger is the
single home of received money: the invoice list, the client statement, the cashflow
listing and the payment filter read it from there.

One dialog serves the whole listing. The row that opens it says which invoice it is
for; the form action is filled in from the `data-action-template` the route rendered
(`__INVOICE__`), and the amount opens prefilled with what is still owed.

**Saving an invoice also writes the project's products.** When the invoice is tagged to a
project, its lines are materialised into `project_products` by
`App\Services\ProjectProducts` — called from the one place the lines are written, so
`store`, `update` and every later edit agree, and again from `copyInvoice()`, so a duplicate
and a proforma-turned-tax-invoice reach the project without waiting for a save nobody makes.
The line owns the product, the quantity, the unit, the rate, the currency and the
specification (its description), and writes them every time; the service reads the lines from
the rows rather than from a relation the caller may have loaded first, because a stale
collection is how an edit stops showing. The project's products tab then shows what the
client was invoiced without anyone typing it there, and the invoice form's own pre-fill (a new
invoice for a project starts from that list) reads what the last document wrote. The service
owns the matching (a line updates its row instead of adding a second one) and nothing else:
the quantity × rate arithmetic stays `ProjectProduct::saving`'s.

The invoice is also what a **project's estimated value** is made of:
`SalesInvoice::countsTowardsProject()` — not cancelled, and not a proforma a tax invoice has
already carried — is the one rule `Project::estimatedValue()` sums, so the project's figure is
read from its documents rather than typed beside them. A proforma counts while it is waiting
for the money and stops counting the moment the tax invoice it asked for exists.

## Chasing the money

A bill that has been sent is not money in the bank, and the office's real work is
the second half of the month: ringing, WhatsApp-ing and emailing. That is recorded
here rather than remembered.

**A reminder is a log row, not a flag.** `sales_invoice_reminders` holds one row
per chase — the invoice, the channel, the day, the words that were sent and what
came back, and who logged it. There is deliberately **no `reminded_at` or
`reminders_count` column on the invoice**: a counter kept beside a log drifts the
first time a log row is deleted, so the listing reads both through
`SalesInvoice::scopeWithReminders()` (`withCount` + `withMax`) — the same two
subqueries-per-page trick the money rule uses.

**The words come from the model.** `SalesInvoice::reminderMessage()` writes the
message: what is owed (`balanceDue()`), how late it is, and the client's link — but
only when `show_client_portal` is on, because the public page exists only then and
a reminder that links to a 404 is worse than one with no link at all. The office
may edit the text in the dialog before sending; the model's version is what is
logged when they do not.

**The chase worklist** is a set of drawer options (`SalesInvoiceFilters::CHASE_KEYS`),
with no quick-link count queries:

| Drawer option | The question |
| --- | --- |
| Due within 7 days | still owed, and falling due this week — the diary |
| Not nudged in a week | still owed, and nobody has asked in seven days — the conscience |
| Nudged this week | still owed, and already asked — so nobody is rung twice |

## Sweeping a selection

The toolbar's bulk bar acts on ticked rows. Each action is the **same** change the
row menu makes, in a loop — there is no second implementation of "mark sent" here.

- **Log a reminder** for a whole selection (the model's words, today, WhatsApp);
- **mark sent** (which also puts the invoice on the portal);
- **show / hide in the client portal**;
- **delete drafts only** — and it says so: a sent invoice is a document the client
  already holds, so anything past draft is skipped and counted in the reply;
- **export the selection**, and its **GST summary**, through the same two exporters
  the screen uses (`?ids[]=` — capped at 500, because a GET URL is not a place for
  ten thousand ids).

The checkboxes hang off the bulk form by id (`form="bulkForm"`) instead of being
wrapped in it: a form around the table would nest the row menus' own forms inside
it, and a nested form never submits.

## The CA's file

`GET sales-invoices/gst-export` is the month-end summary: the invoice **items**
grouped by HSN/SAC and rate, with taxable, CGST, SGST, IGST and total — for the
filters the screen is showing, or for the ticked selection. It reads the items
because that is where HSN and rate actually live (the header only carries totals),
and it leaves **drafts and cancellations out**: they are not tax documents, and a
summary that counted them would state a liability the office never incurred. Both
this file and the invoice CSV describe their filters in the same words, from
`SalesInvoiceFilters::applied()` / `labels()`.

## The sheet

`public/assets/css/sales-invoices.css` defines **no `master-*` class**. It was once a
fork of the design system — twenty-six shared classes redefined with module-tuned
values — which is why the module never quite matched the ledger next door. Only the
module's own names live here (`.si-*`, the line-items table, `.si-total-box`,
`.si-status` tones). A shared class used here would override the design system for
every page that loads the sheet.

`public/assets/js/sales-invoices.js` boots the form's line-item builder **and** the
list behavior (clickable rows, the receipt dialog, and the client link). Every piece
is guarded: the same file loads on the form, which has none of it.

Both are loaded through `$assetVer()` — the module's file lives at a fixed path, so
without a version the browser keeps serving the old sheet after a deploy.

## Routes the module owns

`proforma-invoices.*`, `cash-invoices.*` and `tax-invoices.*` each provide a
fixed-type index, create, store, show, edit and update route. Their read and write
routes pin the document type; cross-type show/edit/update requests return 404 and
the write handlers enforce the fixed type even if a form payload is altered. The
legacy `sales-invoices.*` routes remain for existing all-invoice links. Conversions
continue to use the shared `sales-invoices.convert` and `sales-invoices.convert-cash`
actions below; they have not been moved or forked.

| Method | URI | Name |
| --- | --- | --- |
| GET | `sales-invoices/export` | `sales-invoices.export` |
| PATCH | `sales-invoices/{salesInvoice}/portal` | `sales-invoices.portal` |
| POST | `sales-invoices/{salesInvoice}/payments` | `sales-invoices.payments.store` |
| POST | `sales-invoices/{salesInvoice}/duplicate` | `sales-invoices.duplicate` |
| POST | `sales-invoices/{salesInvoice}/convert` | `sales-invoices.convert` |
| POST | `sales-invoices/{salesInvoice}/convert-cash` | `sales-invoices.convert-cash` |
| GET | `sales-invoices/{salesInvoice}/print` | `sales-invoices.print` |
| POST | `sales-invoices/{salesInvoice}/notes` | `sales-invoices.notes.store` |
| POST | `sales-invoices/{salesInvoice}/returns` | `sales-invoices.returns.store` |
| GET | `sales-invoice-notes/{note}/print` | `sales-invoice-notes.print` |
| PATCH | `sales-invoice-notes/{note}/cancel` | `sales-invoice-notes.cancel` |

The four corrections routes are the state machine's public verbs: an issued
tax invoice's money no longer edits; it moves through credit notes, debit
notes, and returns, and a note is *cancelled with a reason*, never edited.
`docs/invoice-adjustments.md` carries the whole rule.

All of them are declared **before** `Route::resource('sales-invoices', …)`, or
`/sales-invoices/export` is read as an invoice called "export". The client portal is
public and read-only: `GET /public-sales-invoices/{token}`, the token minted when the
invoice is created.

### What a conversion does to the document's life

The tax invoice a conversion creates inherits the proforma's `status`, `sent_at`
and `accepted_at`: the conversion re-papers the same money rather than starting a
document nobody has sent. A draft proforma becomes a draft tax invoice; a
cancelled proforma cannot be converted at all.

### What is owed

*Outstanding* is the Balance column, summed: each standing document's total minus
the money received — drafts included, cancellations aside. The tile and the
footer's own total ask that one question of the same rows, because a tile that
excludes drafts while the column above it prints their balance is a figure the
office stops believing. *Overdue* stays the part of that balance that is late
(`isOverdue()`), and nothing is late before it is sent.

### The cells on the listing

The invoice cell reads down three lines — the number, the type chip (with the PO
when there is one), then the date on its own line, because a date sharing a line
with the chip wrapped mid-year on every row. The money cell's second line is the
item count. A fact nobody filled in says so in words — `No GSTIN on file`,
`No project mapped`, `No due date` — never a dash. And a receipt on the record
page names the cashflow entry it came from and links to it.

### What a client brings onto an invoice

The invoice keeps its own copy of the client — company, brand, contact, email,
mobile, GSTIN, PAN, both addresses in their parts (address line, city, state,
country, pincode) and the place of supply — and the printed invoice lays those
parts out. One list decides what that copy holds: `clientSnapshot()` in
`SalesInvoiceController`. The server fills it when the form opens with
`?client_id=`; the form carries the same list on the client select as JSON
(`data-snapshot` per option, `data-snapshot-fields` for the shape) and the script
applies it by field name, so a pick always lands exactly what a link lands.

Two rules keep it honest:

* **loading shows, picking chooses.** On load the script fills only empty fields,
  because the stored copy is the invoice's and a screen must not rewrite it by
  being opened; picking a client overwrites every field in the list, and clears
  the ones the new client does not hold, because that is the office saying whose
  details they want now.
* **every field in the list has an input on the form.** A value the client holds
  and the invoice prints, with nowhere to see it, is a value the office cannot
  check before it prints — and it would fill only on the deep-link path. Adding a
  field to `clientSnapshot()` without a field on the form fails the module's gate.

### The listing's columns

The listing's table (`.si-table`) states its own geometry: a fixed layout with a
ten-column `<colgroup>` from the view, its own 1080px floor, and its own cell
rhythm. A table whose columns are left to the browser is sized by the longest
thing in each of them — and the longest thing in this one was a sentence in the
footer, so `MP/INV/26-27/001` broke after its hyphen and the money columns took
half the width.

The invoice number, both dates and the figures are `nowrap`; a client's name, a
project's and the notes under the figures still wrap. What *Sales + potential*
means lives with the footer's own note — where there is room for it — not under
the figure.

* **the pick is heard.** Every `.master-select` in this app is a select2, and
  select2 announces a pick with `$el.trigger('change')` — a jQuery trigger, which
  runs jQuery handlers and the inline `onchange` and dispatches **no DOM event**.
  The handler that carries the client's record onto the form is therefore bound
  through the module's `onChange()` helper (jQuery when it is here, the native
  listener otherwise): a DOM `change` listener is the one binding select2 never
  fires, and the fields stayed empty until the invoice was saved and the server
  copied the same snapshot. The item rows' product list is bound the same way.


## Cash invoices and partial PI conversion

- **New Cash** creates a normal, initially unpaid invoice in the `MP/CI/<financial-year>/` series.
  Cash is an invoice type, not a fabricated receipt. Server calculations force GST to zero
  and discard GSTIN/PAN/place-of-supply and item HSN data. Form, record, portal and print
  suppress tax details; cash documents are excluded from the GST export.
- Open a PI and use **Cash invoices from this PI**. Choose an amount or a percentage of
  the **remaining GST-exclusive value**, including proportionate charges/round-off.
  Choose how much existing money to transfer, including zero, **up to the Cash Invoice
  value and available PI receipts**. The default updates when the amount/percentage changes;
  an explicitly entered transfer is kept and validated, not silently increased. A live summary
  shows what will stay on the PI. Several cash invoices can
  reference the same PI. Its original lines and total are historical facts, not rewritten
  physical quantities. Only its uninvoiced remainder remains a receivable.
- Example: PI 100 + GST 18. Cash-invoice 50 → cash document 50, original PI gross consumed
  59, remaining PI 59. Effective total claims are **109**, not 168 or 118. A subsequent
  cash invoice for all remaining base is 50; a subsequent tax invoice for the remainder
  is 59. Cumulative proportional rounding consumes the last cent on the final conversion.
- `source_proforma_id` links children; `conversion_base_amount` / `conversion_total_amount`
  record the GST-exclusive value and original gross value each cash conversion consumed.
  The PI's `cash_converted_*` caches determine `receivableTotal()` / `RECEIVABLE_TOTAL_SQL`.
  List totals, filters, statements, project value and financial closure use that same basis.
- Transfer reassigns opening credit or existing receipt links/allocations, **never writes
  another bank entry**. Cash-mode/cash-account receipts are applied first (even if bank
  receipts were recorded earlier), followed by opening credit, then other receipts. For a
  ₹3,00,000 PI with ₹1,00,000 cash received and ₹50,000 bank received, a ₹1,00,000 cash
  conversion transfers only ₹1,00,000 and leaves the ₹50,000 bank receipt on the PI.
  That retained bank receipt moves to the tax invoice only when its remainder is converted.
  A partially transferred same-currency direct receipt becomes two
  slices of that same entry. FX allocations split native and document amounts without
  changing their combined totals or exchange rate. Direct mixed/FX receipts must first be
  allocated explicitly in Cashflow; an unsupported transfer rolls back the whole conversion.
  Refunds remain intact, and only net receipts can be transferred.
- A tax invoice for the remainder keeps **all original item lines and quantities**, including
  their descriptions, units, HSN, GST rates, discounts, remarks and product references. Unit
  rates and monetary amounts are prorated by `remaining GST-exclusive value / original
  GST-exclusive value`; they are not replaced by a single “remaining amount” line. Unit rates
  allow three decimals and tax-invoice line amounts carry cents across rows. When the exact
  remaining claim cannot be represented consistently with the original quantities and
  three-decimal rates, conversion is refused for Accounts review rather than issuing an
  inconsistent invoice. Invoice discounts and charges reduce proportionately, and round-off
  preserves the exact uninvoiced claim. Project quantities/rates are not rewritten.
  GST stays on the tax remainder only: for a GST-inclusive ₹3,00,000 PI at 18%, a ₹1,00,000
  cash conversion consumes ₹1,18,000 of the original gross claim, leaving ₹1,82,000 to tax-invoice.
- Existing invoices/allocations are **not rewritten automatically** by this fix. If an older
  Cash Invoice received too much, use its audited Delete/reversal and recreate the conversion
  with the correct transfer. Each sibling's reserved value and receipts remain independent,
  including when a tax remainder already exists.
- Untransferred money stays against the PI, including when its remaining invoice value is
  zero: it is then a retained client advance. Such a PI remains in credit/statement queries.
  Fully cash-invoiced PIs without retained credit are superseded. Neither can be invoiced again.
- Source and child documents may be edited or individually deleted subject to the conversion
  reservations, ordinary validation, audit and active-IRN protections. Deleting a child
  returns its reserved value and receipts; deleting the PI detaches surviving children.
  Bulk deletion remains a draft-only operation and does not reverse conversions. Receipts,
  portal visibility and reminders remain available. A draft duplicate is unlinked;
  amount-summary children are detached from the project so they cannot create fictitious
  physical products. See [sent invoice edit and delete](testing/sent-invoice-edit-delete.md).

- Workflow advance/dispatch gates aggregate the complete PI settlement family, not only the
  last child, so an unpaid earlier cash invoice cannot disappear from the dispatch check.

### Delete a converted Cash Invoice

Use **Delete** on the Cash Invoice or its invoice-list row, then confirm the reversal.
This is an individual, permission-checked and audited action. After deletion the ERP
opens the original PI so Accounts can check the restored balance.

- The PI regains this conversion's original base and gross value, **including its original
  GST**. A fully converted PI reopens. Other Cash Invoices and their consumed values stay
  intact, including their previously rounded amounts.
- All opening credit and current receipt links/allocations on the deleted Cash Invoice
  return to the PI, including later receipts, overpayments, refunds and FX allocations.
  No bank entry is created or removed. Native amounts, document amounts and exchange
  rates do not change, so bank balances are unchanged.
- A workflow using this Cash Invoice as its commercial baseline returns to the original
  PI. Payment gates are re-evaluated against the restored settlement family; dispatch may
  become blocked if the restored GST-inclusive claim is no longer fully paid.
- A linked tax invoice for the PI remainder remains in place when a cash sibling is
  deleted: only the deleted cash invoice's reservation is restored. Deleting the tax child
  separately reverses its own reservation and returns its receipts. Unsafe or unknown
  legacy conversion rates require Accounts reconciliation before reversal.
- The invoice, item and attachment metadata and returned financial links are captured in
  the immutable audit register. Public-access tokens are excluded. Attachment files remain
  as audit evidence even though the document and its dependent rows are removed. Deleted
  Cash Invoice numbers stay reserved, including against manually entered replacements.
- PI and child locks, receipt reassignment, cached balances, workflow updates, audit and
  document deletion are one transaction. Missing audit schema, inconsistent conversion
  totals, or a failed delete aborts the entire reversal. The later sales-conversion
  reservation and invoice-audit migrations are also required; coordinate migrations with
  a backup and stopped writers.

### Deployment and verification

Run `php artisan migrate --force` to apply `2026_10_21_130000_add_cash_invoice_conversions`.
No existing invoice values or bank transactions are rewritten by this migration. Once cash
invoices/conversions exist, schema rollback is refused: dropping the links would duplicate
receivables. Use a consistent pre-feature backup for rollback after use.

`php artisan test --filter='CashInvoice(Conversion|Deletion)Test'` covers direct GST-free creation,
partial/full/percentage conversion, chosen retained credit, native/FX receipts, refunds,
atomic rollback, rounding, tax remainder, conversion links, statement reconciliation,
project product/value isolation, itemised/prorated tax remainders (including mixed GST,
discounts and rounding), cash-first capped transfers, and family-wide workflow gates.
`node tools/checks/cash-conversion-check.cjs` audits the form and optionally exercises the
amount/percentage defaults, manual choices and caps in Chromium. Deletion coverage adds
partial/full/sibling reversal, restored receipts/FX/refunds, reserved numbers, tax-remainder
preservation, audit/delete rollback, permissions/CSRF, rendered controls and workflow restoration.
The SQLite module fixtures run the relevant real migrations; they deliberately avoid the
unrelated legacy quote-removal migration, which currently fails on an indexed column during a fresh SQLite installation.


## Create a client without leaving the invoice

On the invoice create/edit form, choose **Add client** beside the Client selector.
Enter the company and optional primary contact, GSTIN/PAN, and billing address.
Shipping defaults to **Same as billing address**; untick it to enter a separate
shipping address, including city, state, country and postal code.

**Save client & use on invoice** saves a normal draft client immediately, selects
it in the invoice’s searchable picker, and fills the invoice contact and address
fields. Product rows, quantities, prices, project and other unsaved invoice values
stay in place. Cancelling the dialog makes no request; an error keeps the dialog
values and invoice entries available to correct/retry. The new client remains in
Clients even if the invoice is later cancelled. This does not approve KYC or grant
client-portal access.

The existing authenticated `clients.quickStore` endpoint accepts the address fields
and returns HTTP 201 with `{client: {id, company_name, client_number, snapshot}}` for
JSON requests. Its ordinary client-list form still redirects to the new client.
Validation/authentication/CSRF errors for JSON quick-create requests remain JSON;
the existing office/sales-manage permission and CSRF guards are unchanged.
`ClientInvoiceSnapshot::from()` is the single mapping used by preselected clients,
existing selector options, inline creation, and server-side invoice saving. The field
contract is populated even when no clients exist yet.

Verification: `php artisan test --filter=InvoiceClientCreationTest` covers creation,
both address modes, validation, legacy redirects, JSON authentication/CSRF failures,
permission checks, snapshot fallbacks, first-client behaviour and form separation.
No database migration is needed for inline client creation.

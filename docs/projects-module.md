# The projects module

A project is the office's record of an order being made: the client it belongs
to, the products and shipment records it involves, the money that moves against
it, and the feedback the client can provide. Legacy workflow evidence is retained
for compatibility, but the project record no longer exposes internal workflow
controls. This file is the design of record for the screens that list and open it. `tools/checks/projects-check.cjs` is its guard,
run with `node tools/checks/projects-check.cjs` before any commit that touches
`resources/views/projects/`, `public/assets/css/projects.css`,
`public/assets/js/projects.js`, or the controller's `index()` and `show()`.

## The list is the shared master-list

`resources/views/projects/index.blade.php` used to be the last list in the ERP
carrying its own composition: a `.projects-page` wrapper, a gradient
`.projects-hero`, four `.projects-stat-card` tiles, its own
`.projects-filter-card`, its own `.projects-modal`, its own money colours. That
copy is why the module never looked like the ledger, the vendors or the clients
next door, and it is gone. The page is now:

```
.project.project-index.master-list
├── .master-stats                 four .master-stat--flat tiles
├── section.master-card           search, the drawer and applied summary  (aria-label="Search and filter projects")
└── section.master-card.master-table-card   the records             (aria-label="Project records")
```

- **The rhythm is the shell's.** The 24px between the two cards is
  `.master-list > .master-card + .master-card` in `master-list.css`. The module
  sheet declares no margin, padding or surface for `.master-card`,
  `.master-list`, `.master-stat`, `.master-table` or `.master-modal` — a second
  definition of the gap is how the two drift.
- **The criteria live in one place.** Search stays visible in the GET form;
  status, health and client are selected in the `projectFiltersDrawer`, opened
  by the shared `<x-filter-trigger>`. The applied summary makes each active
  criterion removable without dropping its siblings. There are no quick status
  or health links and no per-option tally queries.
- **One row is one project.** `Project` cell (name, number, a priority chip
  when the priority is worth saying), client, stage with its progress bar,
  owner, target date (red once it is late and the project is still open),
  value with what is outstanding under it, status and health badges, and one
  `Action` menu — open, quick details, edit, delete. The rows are
  `.project-row.is-clickable` with `data-href`, so the row is the door and the
  inner links keep their own click.
- **The table is the shared table.** It is a plain `class="master-table"` in a
  `.master-table-wrap ui-mobile-cards`, with `MasterList.rowNavigation` and
  `gridShadow` bound to `.project-index`. The density switch and the column
  chooser that used to hang off `data-table-settings` were removed ERP-wide:
  every table keeps the comfortable rhythm and the columns the controller sends.
- **The dialog is the shared dialog.** Quick create is one `.master-modal`
  opened through `window.MasterModal`; the module's own `projects-modal`
  wiring is deleted. Close, backdrop, Escape and the scroll lock are the
  shared layer's job.

## The record page

`resources/views/projects/show.blade.php` used to be a copy of the sheet too: a
`.pd-page` with a gradient hero, a `pd-status-card` whose status form was always
open, a five-box `pd-metrics` row, and a **button strip** of ten tabs whose panels
were all rendered on every request — the active one was a `localStorage` value, so
no panel could be linked to, opened in a second window, or reached by the back
button. It is now the shared record page:

```
.project.project-show.master-list
├── header.master-card.master-header.project-record-header   identity, state, four actions
├── .project-attention            only when the target date has passed
├── .master-stats                 four .master-stat--flat figures
└── .master-tabs-card
    ├── nav.master-tabs            ten links, each ?tab=key, each with its count
    └── .master-tabs-panels        one panel per request
```

- **The tabs are links.** `SHOW_TABS` in `ProjectController` is the one list —
  the view draws the strip from it and the controller validates `?tab=` against
  it (an unknown or retired `workflow` tab lands on the overview). Because each
  sub-action redirects `back()`, editing a project product, adding a document or
  comment, or recording an activity returns to the tab it was posted from; a
  panel can be shared, bookmarked, or opened in a new window. Internal workflow
  controls are not a tab or route on this record.
- **The panels are the shell's.** Each is a `section.master-tab-panel` holding
  `master-card master-card--flat` cards laid out by `.project-blocks` (the
  guideline's 16px between cards), and each panel is *well formed*: the wrapper
  is its only child, and the checks walk the tag stack because the framework
  never reads the markup — a wrapper closed one line early puts every card after
  it outside the grid and nothing complains. Facts are `master-facts`/`master-info`,
  empty blocks are `master-empty-state`, tables are `master-table` inside
  `master-table-wrap` with scoped headers, and dialogs are the shared
  `.master-modal`, closed through `[data-close-modal]`.
- **Published status and progress are administrator-managed.** An administrator
  with the `projects.override` permission can set or clear a persistent status
  and/or progress value from the compact **Admin controls** modal in the record
  header. A reason is required, and the prior published value is retained so
  clearing an override restores it. Project create/edit forms cannot submit these
  fields, and historical workflow recalculation never overwrites them. Financial
  closure is a separate decision with an immutable source snapshot; it does not
  settle invoices, bills or cash allocations. Health, priority and planning dates
  remain ordinary editable project metadata.
- **Update URLs come from the server.** Each edit dialog carries
  `data-update-url="{{ route(...) }}"` with an `__ID__` placeholder and
  `projects.js` binds it through `bindUpdateUrl()`: a hand-built
  `/project-products/12` misses an install served from a sub-path. A generic
  `[data-modal-open="id"]` binder opens the same dialog from a second door (an
  empty state), so an empty table is never a dead end.
- **One colour vocabulary.** The `.status-*` and `.health-*` tones are scoped to
  `.project` and shared by both pages, so a status reads the same in the list,
  in the record header, in the administrator controls and in the log.
- **The feedback tab is a record panel, not a copy of the feedback module.** The
  ask is issued from here (one live link per kind, refused while it is open), the
  answers are read here, and every door leads into `feedback.*` — that is where the
  queue lives. Its chrome is this page's vocabulary like the other project tabs:
  `feedback.css` (`.fb-*`) is only loaded by the feedback pages, so a class from
  that sheet landing here would arrive with no rules at all.

**What a project is worth is its documents'.** `estimated_value` and `budget_amount` were
typed on the project form — *Estimated Deal Value* and *Project Budget* — while the invoices
and purchase documents that decide both were raised in their own modules, so a project could
claim a value no invoice agreed with, and the budget nothing else read was wrong from the day
it was typed. Both columns are dropped (a guarded migration, empty `down()`, and the create
migration no longer makes them), and both figures are derived where they are read:
`Project::estimatedValue()` sums the tax invoices and the proformas no tax invoice has carried
(`SalesInvoice::countsTowardsProject()`), `Project::budgetAmount()` sums the purchase orders
and the bills (`PurchaseInvoice::countsTowardsProject()`). Cancelled documents are on neither
figure, a converted proforma and a billed order are carried by the document that superseded
them, and a document raised in another currency counts at the rate it was raised at. The
four document relations ride along in the list's eager load, so a page of projects costs four
queries and not four per row, and the screens that print either figure read the accessor —
the list's Value cell and its quick-details drawer, the record page's *Estimated value* stat
(with the budget and what was spent in the *Profit/Loss* sub), and the *Money at a glance*
card's *Estimated value* and *Budget* facts. `Outstanding` stays the derived difference,
`estimatedValue() - inward`. `paymentTotals()` is still the ledger's: a credit is money in, a
debit is money out.

**A project payment used to be its own row.** A payment entry used to be its own row — recorded on the
project, published to the client with its own flag, and counted beside the ledger entry that
carried the same receipt. Two rows for one payment is two facts to keep in step, so
`project_payments` is dropped (a guarded migration, empty `down()`), with the model, the
controller, the three `projects.payments.*` routes, the modal pair on the record and the
`project_payment_id` column on project attachments. The Payments panel reads
`cashflowEntries` — all of them, every status, because the office may see what is not
confirmed — and `paymentTotals()` sums the same relation, so the Payments panel's figures and
the record's stat row cannot disagree. What a *client* sees is one definition, in
`app/Services/ProjectReceipts.php`: ledger entries tagged to a published project,
`moneyIn()` (a credit), `booked` or `reconciled`. The portal's payments page, the portal
dashboard's tally, a project's receipts tab on the portal and the statement of account all
read that service, which is why the four answer the same way.

**The documents a project generated are read from the modules that raise them.** The
Invoices tab is four sections — the tax invoices the client owes, the proformas that asked
for the money first, the purchase orders placed for the job, the vendor bills recorded
against it — and not one of them is a row this module writes. A project does not raise an
invoice: the invoices module does, and the row carries `project_id`. The tag is the whole
link, so the tab reads the same rows the invoice listings do, through the four relations on
`Project` (`taxInvoices`, `proformaInvoices`, `purchaseOrders`, `bills`), and the reader
that loads them is also the list the tab's tally counts. A document appears here the moment
it is tagged — there is no second add, no copy kept in step, and a converted proforma keeps
its row and wears "Converted" rather than vanishing.

Each row reads the money the way its own module does: `stateKey()`/`stateLabel()` for a
sales invoice (late, paid, part paid — or the document's own state), `status`/`statusLabel()`
for a purchase document, and `receivedAmount()`/`paidAmount()` for the money, which come
from the ledger rows the relations eager-load. Nine new tones join the module's one colour
table — `status-paid` and `status-approved` in the done green, `status-partial` and
`status-received` in the amber "somebody has to act", `status-sent` and `status-accepted`
in the moving blue, `status-overdue` in the stopped red, `status-converted` and
`status-billed` in the purple "a later document carries this one" — and the check reads the
vocabulary off the models, so a state the badge can print without a tone in either theme
fails rather than shipping a grey pill. The strip and the `@if`/`@elseif` chain below it are
read against each other too: a tab added to one list and not the other is a link that opens
nothing or a panel nobody can reach, and neither throws.

**The products are the documents' rows.** A project product used to be typed in on the
project, and the sales invoice form pre-filled its lines from that list — the same product
entered twice, and an invoice raised before anyone filled the tab left the project looking
empty. It runs the other way now: the lines the office already raises are the facts, and
`App\Services\ProjectProducts` materialises them into `project_products`. The sales
controller calls it where its lines are written (`syncItemsAndTotals`, which both `store` and
`update` go through — a call on `store` alone would miss every edit) **and again in
`copyInvoice()`**, which is what a duplicate and a proforma-turned-tax-invoice hand their
lines to; the purchase controller calls it from `afterSave()`, the module's own post-save
hook, so a PO and a bill write here too.

The reader inside the service reads the **rows**, not the relation as it stands: `load()`,
never `loadMissing()`. The callers rewrite their lines and this writer runs at the end of
that write, so a relation already loaded — `copyInvoice()` walks `$source->items` — would
hand it the lines the document no longer has. That failure is silent and shaped exactly like
the bug it caused: the invoice saves, the ledger moves, and the project's product keeps the
values from the edit before.

Whichever document mentions the product first creates the row; after that the two kinds own
different facts and never write over each other. A **sales line** owns what the client sees —
the product, the quantity, the unit, the rate, the currency, and the specification, which is
the line's description — and it writes all of them **on every save**, which is what makes an
edit to an invoice or a proforma show up on the project. One exception, and it is deliberate:
an empty description writes nothing, so clearing the words on the invoice leaves the project
the last specification it had rather than blanking it. The tab prints that specification as
the invoice does — `{!! nl2br(e($projectProduct->notes)) !!}` — so its own line breaks
survive instead of folding into one long line. A **purchase line** owns what we buy — the vendor, and the supplier's own
`vendor_bill_number` (our number is not a vendor invoice number, which is why the tab can
still say "No vendor invoice"), and it seeds the ordered quantity only on a row it is the
first to mention, because the client's invoice owns that figure once it exists. A line is
matched to its row before anything is written — the row it already points at
(`project_product_id`), then the same product, then the same name — so re-saving an invoice
updates a product instead of adding a second one. Nothing is ever deleted: a project product
carries historical execution evidence, comments and attachments, and a line dropped from a draft
invoice must not take the job's work with it. And `total_amount` is still only written by
`ProjectProduct::saving` — quantity × rate, once — because a second arithmetic is how the two
start disagreeing.

The tab has **no add door and no delete door**. Adding by hand is what made the same product
exist twice in the first place, and deleting is the wrong verb for a row with historical execution
evidence, comments and attachments — a line dropped from a draft invoice must not take the job's
work with it. Gone with them: `ProjectProductController::store()` and `destroy()`, the
two routes, the add modal, the row's delete form, and the `$products` / `$vendors` master
lists the modals fed (the controller's `productModelAvailable()` / `vendorModelAvailable()`
guards went too; `products.vendor` is eager-loaded instead, so the tab still names the vendor).

What the tab keeps is the project's own half of the row, and only that: the edit dialog asks
for **status, expected ready, actually ready and notes**, and the controller validates exactly
those four — so a crafted form cannot overwrite a fact the invoice owns. The header sub says
whose facts they are (product, quantity, rate, currency, vendor, the supplier's document number
are the documents'), the empty state offers the two doors that *do* fill it — *Raise an
invoice* and *Record a purchase* — and `ProjectProduct::saving` remains the only writer of
`total_amount`.

Project progress is a published project field, not a live calculation from legacy
workflow steps. An administrator with `projects.override` may set or clear it,
with the prior value saved for restoration and every change audited. Project create/edit
forms and tracking updates cannot submit status or progress; the overview's
administrator controls are the only write path.

## How the sheet is scoped

`.project-index` on the list and `.project-show` on the record are the two
scopes; `.project` carries the one thing they must agree on — the status, health
and band tones. Nothing else in the sheet is a page scope, which is why the
colour vocabulary is the only rule group whose selector is not the page's.

The form is the third: its root is `.project-form-page`, the name the sheet
scopes the form's own stack (18px between its cards), its required marker and
its help text to. A root that spells another name leaves those rules unread —
the form's cards sit flush and the asterisks go grey — so the root class is a
fact the check reads, not a decoration.

## One writer per fact

| Fact | Written by | Read by |
| --- | --- | --- |
| how many projects are in each status | `ProjectController::index()`'s one grouped status query | the left figures row; the drawer filters status and health without separate option-count queries |
| whether the client sees this project | `projects.show_client_portal`, written by the project form | the login portal's dashboard, project list and record; the office record's *Client portal* card |
| what a project is worth, and what it may spend | `Project::estimatedValue()` (tax invoices + un-converted proformas) and `Project::budgetAmount()` (purchase orders + bills) — derived from the documents, not a column; the `estimated_value` / `budget_amount` columns are gone | the Value cell, the quick-details drawer (Estimated + Budget), the record page's stat row, the *Money at a glance* card |
| what has been received and spent | `Project::paymentTotals()` (`cashflowEntries` — the ledger is the source of truth for money movement; the `project_payments` table that used to add a second copy is gone) | the stat row, the quick-details drawer, the Payments panel |
| what a row's relations are | the list's `with([...])` | the row, the drawer — `paymentTotals()` reuses the eager load instead of querying per project |

The four figures are derived from the grouped status counts (`total` is their
sum, `waiting` is client + vendor). The list uses one grouped query for its
status figures and no separate health-count query to decorate removed quick
links. It paginates at 25 with `withQueryString()`, so drawer filters and search
keep their page context.

## What the module sheet owns

`public/assets/css/projects.css` is loaded by the office list, the project form
and the tabbed project record. It owns:

- the domain's colour — `.status-*`, `.health-*` and `.band-*` tones, the
  priority chip, the late date, and their `:root[data-theme="dark"]`
  counterparts. The state table is one row per meaning, so a word is the same
  colour wherever the record prints it: the band words come from
  `FeedbackVocabulary`, the follow-up badge borrows the table's own *somebody
  else has to act* (amber) and *stopped* (red) rows rather than inventing two;
- the list's own cells (`.project-table-name`, `-meta`, `-stage`, `-progress`,
  `-date`, `.project-col-actions`), every one of them scoped under
  `.project-index`;
- the client portal's project cards (`.projects-project-card`, `-mini-grid`,
  `-progress`, `-chip*`, `-top-bar`, `-number`, `-meta-row`, `-footer`), which
  `resources/views/client_portal/projects/index.blade.php` still renders and
  which must not be deleted with the office list.
- the record page's own compositions — the header, the two-column grid, the
  thread rows, the progress track, and the feedback tab's
  `.project-feedback-*` (the link row, the score line, the verbatim note, the
  issue form), every one of them built out of shell classes;
- the panel card itself, `.project-detail-card`. The shared `.master-card` is a
  surface with **no padding of its own** — the list pages inset their bars
  instead, which is why a flush list card reads correctly — so a record panel
  that holds facts, stats or a table directly has to bring the inset, or every
  row runs into the border and the page reads as one undivided block. The card
  carries the guideline's 22/24 (16/18 on phones) exactly as
  `.client-detail-card` and `.vendor-detail-card` do, so the three records sit
  the same way, and it zeroes `.master-table-wrap`'s list-page `margin-top`
  because a section head already spaces the table above it;
- **nothing else.** A rule that names a `master-*` / `core-*` class must also
  name one of this module's scopes — `.project`, `.project-index`,
  `.project-show` or `.project-form-page`. A bare `.master-field input` (`padding: 10px
  11px`) used to beat the shell's `.master-input` (`padding: 10px 14px`) on
  every projects screen, so the same control was a different size here than
  everywhere else; the legacy page's field geometry and the form's label
  colours are scoped to their own pages now, and the checks refuse a rule that
  places a shell class on its own.

One screen is still outside this file's scope: the form
(`projects/form.blade.php`, `pf-*`). The client's own view of a project is the
login portal's screen (`client_portal/projects/show.blade.php`), which loads the
portal's own sheets — there is no second, public copy of the record any more.
Everything the record page renders is in scope. The header opens administrator state controls in a compact modal, and the Payments tab owns the financial-closure snapshot; shipment readiness and dispatch evidence are managed on the shipment, packaging and document surfaces.

## Checks

`tools/checks/projects-check.cjs` (60 checks) pins the composition above: the
root is the master-list, the two cards sit in that order, the gap is not
declared in the module's sheet, drawer controls and removable applied filters
match the query, there are no status/health quick-filter links or per-option
tallies, the columns are named in the order the table draws them, the figures
come from the grouped rows, the row's relations are eager-loaded and
`paymentTotals()` reuses them,
the row says it is a link, the module sheet declares no shell class and keeps
every portal class, the dialog is the shared modal opened through
`MasterModal`, and every route the screen links to is registered — and the
record page's half: the shared shell and tab strip, `SHOW_TABS` as the one list,
one panel per request, the drawer form, the server-emitted update URLs, the
shared facts, tables and empty states, a tone for every state the models offer
in both themes (the bands come from `FeedbackVocabulary`, the initials from the
client pages' idiom rather than a `Str::of()` chain), and the feedback tab as a
record panel that owns its own wrapper and wears no class from another sheet.
The last checks are about the markup telling the truth: every class a module
screen names is defined — by a rule in one of the app's sheets or by another
screen — so a tag's private vocabulary cannot come back without a rule to render
it, and every panel the record draws wears `.project-detail-card`, because the
shared surface carries no padding and a panel that does not bring its own is a
panel whose rows run into the border.

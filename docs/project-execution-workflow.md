# Project execution, retained history and current readiness

## Current operating model

The internal project-workflow command centre has been retired. Project records no
longer show a Workflow tab, approval controls, QC-entry/history screens, workflow
bypass forms, the coordinator queue, the exception register or workflow settings.
The corresponding internal routes/controllers/views are removed. An old
`?tab=workflow` link opens the project overview instead.

New full and quick project creation do not create workflow instances. The
explicit `ProjectWorkflowExecution::start()` service remains available for
legacy compatibility, but no internal workflow-start route or current office
action invokes it. Existing workflow, approval, quality-inspection, exception,
gate-evaluation and override rows remain in the database as historical evidence;
they are not exposed as current internal actions, and workflow recalculation does
not publish project status or progress. The project activity/log page filters
those retired internal workflow and QC details. The authenticated client
portal's decision endpoint is preserved for approval requests that already exist.

This retirement does **not** remove the operational source records. Products,
Purchase Orders, invoices, cashflow, Packaging Lists, project documents,
shipments, delivery receipts and feedback remain managed in their own modules.

## Published project state

Project status and progress are project-owned, informational fields. Normal
project create/edit and tracking forms cannot submit them. An administrator with
the `projects.override` permission can set or clear the permitted status and
progress value from the compact **Admin controls** modal in the project header.
A reason is required. The previous value is stored when an override is first
applied, so clearing it can restore that value. Each change writes a private
`admin_state_changed` audit log with before/after values.

Historical workflow calculations may continue to refresh their own workflow
snapshot, but they do not overwrite `projects.status`, `projects.stage`,
`projects.progress_percent` or `completed_at`.

## Financial closure

The project **Payments** tab displays a live financial snapshot assembled from
active sales documents, vendor bills, their receipts/payments and project-attributable
unallocated cash. It is kept off the overview so the overview stays focused on the
project summary. Currency totals remain separate; they are never netted or
converted. The snapshot records source identities and a SHA-256 fingerprint.
It is independent of operational workflow readiness and can be taken for a
project with no workflow instance.

- **Financially complete:** a user with `projects.manage` may close only when
  receivables, payables, client/vendor advances and unapplied project cash have
  no outstanding amount. The server re-reads the live balances in the closure
  transaction and requires a reason and explicit confirmation.
- **Closed with outstanding financials:** an administrator with `projects.override`
  must provide a substantive reason, acknowledge that the balances remain live,
  and enter an expected resolution date. The closure does not pay, cancel, hide
  or otherwise mutate any invoice, bill, receipt or allocation.
- **Reopen:** a manager records a reason and confirmation. The new decision
  restores the recorded pre-closure project state where available; it never
  deletes or rewrites earlier closure history.

Every decision is append-only and stores the pre-closure state, exact financial
snapshot, actor, time and reason. New closure rows may have a null
`project_workflow_id`; that nullable link is retained only to associate older
workflow-based decisions. `ProjectFinancialClosure::snapshot()` marks legacy
operational readiness as retired and supplies an empty operational-step list so
old workflow controls cannot block a current financial closure. The office
finance routes `projects.closures.close`, `projects.closures.close-outstanding`
and `projects.closures.reopen` remain distinct from the retired
`projects.workflow.*` action family.

The client decision endpoint is a separate authenticated-portal surface:
`POST /client-portal/projects/{project}/approvals/{approval}/decision`
(`client-portal.projects.approvals.decision`), protected by the client-portal
middleware. It is not an internal workflow route and remains for already-issued
client decisions.

## Shipment dispatch readiness

Shipment readiness is inspected from current shipment, project-product, packing,
quality, approval, document and payment evidence. It works even if the project
has no workflow. A warning is advisory and does not create an approval, bypass,
packing allocation or completion record.

The following remain blocking on the first dispatch / status update:

- every shipment line that is present must have a direct project-product
  identity belonging to the same project and referring to an active product;
- every present line must have a positive quantity.

A shipment with no product lines can still change status. Its empty product list
is reported as an advisory readiness warning; staff should add product lines if
the shipment carries goods. Product identity and positive-quantity checks remain
blocking for any lines that are present.

Missing or incomplete readiness evidence is reported as a warning while the
shipment status remains saveable. This includes a missing/unconfirmed linked
Packaging List or failed automatic packing checks; short or excess packed
quantities; over-allocation across shipments; missing/insufficient passing QC;
incomplete historical artwork/PPS approvals; missing required project dispatch
documents; missing proof of delivery when delivered; and an unpaid or
unverifiable pre-dispatch balance. The current warning is re-evaluated against
source records on shipment creation/edit, tracking changes, history edits and
history deletion. It does not make the underlying financial, packing, quality or
approval obligation disappear.

A confirmed linked Packaging List can satisfy the packing-list document check
when its current content passes the automatic verifier. POD can be evidenced by
a project attachment or a delivery receipt. Delivery receipts keep their
quantity reconciliation rules even though receipt/POD attachment evidence can
be optional.

Legacy dispatch-gate evaluations and overrides remain immutable history. They
are not required for the current warning assessment and no internal route remains
to create or revoke a workflow bypass.

## Legacy feedback automation

Feedback issuing, response capture and follow-up ownership remain in the Feedback
module and authenticated client portal. The bounded `projects:feedback-closure`
schedule is retained only for **existing legacy workflow instances**: it refreshes
eligible historical close-out requests, sends due reminders (after three and
seven days, up to the existing two-reminder limit) and raises deduplicated
operations alerts before the daily office briefing. New project creation no
longer makes projects eligible for this workflow-based automation; staff can
continue to issue feedback requests through the Feedback module.

Workflow-wide Settings screens are retired. Existing `OfficeSetting` values
remain available to compatibility code and current shipment-readiness checks,
but are no longer editable through a Settings page.

## Migration and verification notes

- `2026_11_01_100000_add_project_manual_state_overrides.php` adds the manager
  override and restore-value columns. Its downgrade refuses to discard active
  overrides or manual-closure statuses.
- `2026_11_05_124000_make_project_closure_workflow_optional.php` makes the
  historical workflow foreign key nullable for new workflow-independent closure
  decisions. Its downgrade refuses while a null-linked closure exists.
- The closure FK alteration and rollback guard must be verified on the supported
  SQLite test schema and native MySQL schema before deployment. Take a backup and
  use a coordinated migration window; do not infer migration safety from source
  inspection alone.

`tools/checks/project-workflow-check.cjs` guards the retirement boundary and the
surviving project, closure and shipment-readiness contracts. Integration and
native-database tests remain necessary to verify persistence, transaction
locking, migration behavior and the user-visible warnings.

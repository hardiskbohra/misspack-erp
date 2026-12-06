# Legacy workflow synchronization and history preservation

> **Current boundary:** the former Workflow-tab grouping UI, bypass forms, coordinator queue and exception register are retired. This file now documents only backend compatibility for explicitly started or pre-existing legacy workflows; it is not an acceptance spec for current office screens. The current operating model is in [project-execution-workflow.md](../project-execution-workflow.md).

## Retained compatibility contracts

- New full-form and quick-created projects do not create workflow rows. `ProjectWorkflowExecution::start()` remains an explicit compatibility service for a legacy workflow or fixture; it is idempotent, but there is no internal workflow-start route or current office action that invokes it.
- When a legacy workflow is explicitly started or synchronized, its project-wide steps and eligible sales-product steps remain distinct. Product-specific step identity stays tied to that project product; ordinary synchronization preserves completed status, notes and timestamps rather than collapsing the product lanes.
- Workflow calculations remain snapshots on the historical workflow records. They do not publish project status, stage or progress; those are project-owned values managed through the separate authorized project-state control.
- Retiring the screens does not delete historical workflow, step, evaluation, approval, QC, exception or override records. The old grouping labels, tab badge, exception counts and per-step bypass controls are not current UI requirements.

Sales-source matching, purchase-only legacy history, scope re-entry and workflow-optional shipment readiness are specified in [project-workflow-sales-items.md](project-workflow-sales-items.md). Financial closure is independent of whether a project has any workflow; see [project-admin-controls.md](project-admin-controls.md).

## Evidence status

No application tests or browser checks were run during this hand-off continuation. This file previously included verification dated **1 November 2026**, which is after the hand-off date of **25 October 2026**; those future-dated results are not treated as evidence and have been removed. See [execution-baseline.md](execution-baseline.md) for the reported PR-head results and their limits. Catalogue links are traceability only, not proof of execution or coverage.

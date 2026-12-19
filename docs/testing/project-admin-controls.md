# Project state and finance-only closure — current acceptance

> **Current boundary:** project-state administration and financial closure remain current. Internal workflow/bypass, coordinator-queue, exception-register and approval/QC-entry surfaces are retired; legacy records remain stored. This document replaces the former workflow-bypass/manual-close acceptance note. See [project-execution-workflow.md](../project-execution-workflow.md).

## Project state

- The record header opens a compact **Administrator controls** modal; status, progress and a short required reason are the only inputs. The modal is available from each project detail tab and only to users with `projects.override`.
- The overview omits the Financial closure panel. The panel remains under **Payments**, where its source balances and audited close/reopen actions stay available.
- Normal project creation/editing cannot mass-assign status, stage or progress. An administrator with `projects.override` may set or clear the permitted manual status/progress override through the project record, with a required reason and private audit history.
- Clearing an override restores the recorded prior project state. Workflow recalculation remains separate and cannot write project-owned status, stage, progress or completion time.
- The explicit `ProjectWorkflowExecution::start()` compatibility service remains available for an explicitly started legacy workflow, but neither full nor quick project creation invokes it and no internal workflow-start route remains.

## Financial closure

- **Financially complete:** a user with `projects.manage` may close only after the current finance-only snapshot shows no outstanding receivable, payable, advance or unallocated project cash. The transaction re-reads source balances and records a reason and confirmation.
- **Closed with outstanding financials:** an administrator with `projects.override` must provide a substantive reason, acknowledge that balances remain live and supply an expected resolution date. Closure does not settle, hide or mutate the underlying invoices, bills, receipts or allocations.
- **Reopen:** an administrator records a reason and confirmation. The new decision restores the prior project state where available; earlier closure decisions remain in history.
- These decisions do not depend on a workflow. `project_financial_closures.project_workflow_id` is nullable for new workflow-independent records; the migration downgrade refuses to restore a mandatory workflow link while a null-linked closure exists.
- The three finance routes (`projects.closures.close`, `projects.closures.close-outstanding`, and `projects.closures.reopen`) are distinct from retired internal workflow routes. The authenticated client-portal approval decision remains a separate portal surface, not an office workflow action.

Historical workflow approvals, bypasses, inspections and closure links are not converted into current controls, and their stored rows are not removed by this retirement. Shipment readiness warnings remain warnings; they do not fabricate approvals or bypass decisions.

## Evidence status

No application tests were run during this hand-off continuation. Catalogue cases `IT-PROJECT-006`, `IT-PROJECT-007`, `IT-WORKFLOW-001` and `IT-WORKFLOW-008` describe the current state/closure, no-auto-start, explicit-start compatibility and retirement contracts; their links are not execution results. The prior verification section was dated **1 November 2026**, after the hand-off date of **25 October 2026**, so its future-dated results have been removed. Reported results for PR head `dae0860` are documented in [execution-baseline.md](execution-baseline.md); they predate and do not verify the current uncommitted changes.

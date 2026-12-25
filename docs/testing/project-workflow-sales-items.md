# Legacy workflow sales-item scope

> **Historical compatibility only.** New project creation does not start workflows, and the internal workflow UI, approval/QC entry screens, bypass forms, coordinator queue and exception register are retired. The retained sales-scope logic applies only when an existing or explicitly started legacy workflow is synchronized. Current behavior is described in [project-execution-workflow.md](../project-execution-workflow.md) and [shipment-readiness-warning.md](shipment-readiness-warning.md).

## Retained data and calculation contracts

- A legacy product lane is in active scope only when the same-project product is non-cancelled and represented by a non-cancelled sales document item. Draft sales documents remain in scope; purchase-only items do not create sales workflow lanes. Actual purchase obligations remain part of finance closure.
- An explicit `project_product_id` link is authoritative. Older unlinked invoice lines may match a same-project product only when the catalogue ID or normalized name resolves unambiguously. Ambiguous and cross-project references remain visible for review; scope matching does not rewrite invoice lines or invent associations.
- Cancelling/removing the last eligible sales source removes the product from active legacy calculations without deleting its historical workflow steps, evaluations, approvals, inspection evidence or overrides. A later re-entry must not silently treat an obsolete override as a new approval.
- Repeated and concurrent synchronization of an explicitly started legacy workflow must preserve its existing product-specific history and use the project lock before changing workflow state. These are service/data-integrity contracts, not a user-facing workflow action or proof of deadlock freedom.
- Shipment readiness is workflow-optional and inspects current source evidence for all project products, including purchase-only products. Missing or insufficient packing, QC, historical artwork/PPS approval, paperwork or balance evidence is advisory; invalid project-product identity or non-positive quantity on any present shipment line remains blocking. An empty shipment product list is advisory and does not block a status change. Warning-only checks never create approval, bypass, packing allocation or completion records.
- The authenticated client-portal approval decision remains available for an existing client decision request. It is separate from retired internal approval and workflow actions.

## Evidence status

No application tests or browser checks were run during this hand-off continuation. This file previously included verification dated **1 November 2026**, after the hand-off date of **25 October 2026**; those future-dated results are not treated as evidence and have been removed. Catalogue case `IT-WORKFLOW-010` is a design/traceability contract, not proof that its linked cases ran. See [execution-baseline.md](execution-baseline.md) for the reported PR-head results and limits.

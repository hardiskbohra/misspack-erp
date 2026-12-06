# MissPack ERP — testing and TDD hand-off

Prepared **25 October 2026** from this repository, not a generic ERP template. Here **TDD means Test-Driven Development**.

## Deliverables

| Deliverable | Contents |
|---|---|
| [Unit test cases](unit-test-cases.md) · [spreadsheet CSV](unit-test-cases.csv) | 107 unit-test designs with IDs, priority, preconditions, inputs, steps and expected results |
| [Integration test cases](integration-test-cases.md) · [spreadsheet CSV](integration-test-cases.csv) | 236 integration designs, including cross-module money, privacy and legacy-workflow compatibility |
| [Test strategy](test-strategy.md) | Boundaries, risks, environments, acceptance criteria and release gates |
| [TDD playbook](tdd-playbook.md) | Concrete red–green–refactor workflow, regression discipline and a real next-test example |
| [Fixture specification](fixtures.md) | Deterministic people, currencies, documents, product lanes, dates and files |
| [System journeys](system-journeys.md) | End-to-end integration sequences with quantitative reconciliation points |
| [Traceability matrix](traceability.md) | All 33 domains and links between requirements, designs and executable evidence |
| [Execution baseline](execution-baseline.md) | Actual results, corrected legacy-test contracts, unexecuted checks and open defects |
| [Source inventory](source-inventory.json) | Every discovered controller, service, model, test file/method and source check |
| [Route inventory](route-inventory.json) | A **stale, manually filtered 506-entry snapshot** with methods, names, actions and middleware; retired workflow routes and other changes remain, so it is not a current route list or endpoint count |

A source inspection of `routes/web.php` found no current internal project-workflow action routes. The administrator project-state and finance-only closure routes remain, as does the separate authenticated client-portal decision endpoint. This was a source review, not a full route export: `vendor/autoload.php` is absent in this checkout, so no current endpoint count is claimed.

**343 designed cases (107 unit and 236 integration) are not 343 automated or passing scenarios.** The catalogue links 193 cases to specific executable methods; some links are deliberately labelled partial. There are more existing regression methods than catalogue links. The source inventory is broader than the curated catalogue, and neither is a code-coverage report. The entire system is **not** exhaustively automated or certified by this hand-off.

### Coverage scope

Authentication/RBAC; people/payroll; clients/KYC; vendors; products/pricing; leads; projects/product lanes and administrator state; explicitly started legacy workflow compatibility, stored approval/QC evidence and workflow-independent financial closure; Packaging Lists and labels; shipment readiness, dispatch and delivery; PI/cash/tax invoices; purchase documents; cashflow/allocations/transfers; recurrence; statements; fixed assets; organisation; office services; tasks; notes; feedback; briefings; global search; settings; client portal; vendor portal/shares; dashboards; audit; files; shared UI/print. Internal project-workflow, approval/QC action screens and the coordinator queue are retired; the catalogue's related designs describe legacy evidence or compatibility, not currently available office actions. Full and quick project creation do not start workflows; the explicit `ProjectWorkflowExecution::start()` compatibility service remains for legacy use, without an internal start route.

**Previously reported full run at PR head `dae0860`:** portable PHPUnit **956 tests / 23,332 assertions** (no failures; one existing mock-transport notice) and strict native MySQL 8.0.14 **77 tests / 782 assertions**. GitHub Actions' push and pull-request PHPUnit/MySQL jobs passed for that commit. This evidence predates the current uncommitted project-workflow retirement changes and does **not** verify this worktree; no application test suites were run during this continuation. The catalogue validator checks designs and method links only. See [execution-baseline.md](execution-baseline.md) for the report and limits. The original testing-pack baseline was **427 tests / 14,986 assertions** (134 added in that task). See [searchable-selects.md](searchable-selects.md) for shared dropdown/search and print-filter design verification, [statement-print-preview.md](statement-print-preview.md) for new-tab print/download and real A4 verification, [statement-list-filters.md](statement-list-filters.md) for statement filter verification, [dashboard-consolidation.md](dashboard-consolidation.md) for current analytics verification and [delivery-receipt-print.md](delivery-receipt-print.md) for print/PDF verification; complete system journeys and real concurrency remain separate follow-up gates.

## Executable foundation

The tests cover permission resolution and implication, employee privacy and field allowlists, depreciation arithmetic, file policy boundaries, client-portal enablement, real HTTP office-access boundaries, note ownership/CRUD, legacy workflow idempotence and independent product lanes, project-owned state/closure, and route-boundary retirement. Existing financial, packaging, shipment and dashboard regressions are retained. `tests/Support/IsolatedDatabase.php` provides opt-in disposable fixtures without touching an installation database.

`phpunit.xml` now discovers **Unit**, **Feature** and **Integration** suites. Production-dialect reporting tests live separately in `tests/Database`, invoked through `phpunit.mysql.xml`.

## Run locally

Prerequisites: PHP 8.4+, Composer, Node 22+, SQLite PDO, mbstring, DOM/XML, bcmath, GD and ZIP. Use the repository's locked Composer dependencies. Do not use customer data, a live `.env`, or production database credentials for testing.

```sh
composer install --no-interaction --prefer-dist
vendor/bin/phpunit                         # complete portable suite
npm run test:integration                   # real HTTP/database integration subset
npm run test:contracts                     # catalogue + dashboard behaviour + Blade checks
APP_ENV=testing npm run test:routes         # refresh-detection for declared routes

# Focused TDD loop:
vendor/bin/phpunit --filter PermissionMatrixTest
vendor/bin/phpunit --filter ProjectWorkflowExecutionTest
vendor/bin/phpunit --filter CashInvoiceConversionTest
```

The default XML uses in-memory SQLite, array sessions/cache, and a **test-only**, non-secret encryption key. Integration fixtures replace their connection explicitly. Never run a destructive migration or concurrency test against an existing installation.

For native SQL verification, provision a **disposable** MySQL database named `misspack_erp_test`, then supply test-only host/user/password values through environment variables:

```sh
APP_ENV=testing DB_HOST=127.0.0.1 DB_USERNAME=YOUR_LOCAL_TEST_USER \
  DB_PASSWORD=YOUR_LOCAL_TEST_PASSWORD npm run test:mysql
```

The MySQL XML forces the test database name and the stock test classes reject any database whose name does not end in `_test`. Tests use that disposable schema, and some create/drop randomly named fixture tables. MySQL CI also runs the **whole fresh migration chain** against its isolated service, separately from SQLite fixtures. For the original testing-pack baseline, the native aggregation CI job passed in [run40176652907](https://github.com/hardiskbohra/misspack-erp/actions/runs/40176652907); subsequent local MySQL results are recorded in the linked feature verification notes.

## Update this pack

Edit `catalogue.json`, not the generated Markdown/CSV or matrix:

```sh
npm run test:catalogue:build
npm run test:catalogue
APP_ENV=testing php tools/testing/export-routes.php
APP_ENV=testing npm run test:routes
```

The catalogue checker rejects duplicate IDs, missing case fields, missing source files, nonexistent linked methods, and stale generated exports. It does not execute those PHP methods. Add an exact `tests/...Test.php#test_method` reference only after implementation, and use `evidence_scope: partial` when it proves only part of the design. Record execution separately, not as a guessed pass flag in JSON.

## Release caveat

A passing portable suite is necessary but not sufficient. The asset-disposal probe found a documented prorating discrepancy; native MySQL migrations/aggregation now pass in CI, while real concurrent writers, cross-tenant portal downloads and full browser journeys remain explicit follow-up gates. See the baseline and prioritised TDD backlog before treating the ERP as release-certified.

### Vendor KYC

See [vendor-kyc.md](vendor-kyc.md) for acceptance, staged maker/checker workflow,
manual sharing, private evidence, genuine Red/Green results, responsive browser
checks, migration/deployment and native two-connection locking verification.

See [audit-register-ui.md](audit-register-ui.md) for the shared Audit register
pagination, read-only evidence modal, responsive/keyboard verification and TDD evidence.

See [media-avatar.md](media-avatar.md) for public/private media routing, photo-first
user avatars, KYC textarea styling, genuine TDD/security/browser evidence and deployment.

See [detail-photo.md](detail-photo.md) for direct detail-page photo editing,
permission/validation/storage safety tests and responsive keyboard/browser evidence.

See [stock-register-edit-delete.md](stock-register-edit-delete.md) for stock correction and reversible-archive acceptance criteria, regression inventory, local verification and remaining limits.

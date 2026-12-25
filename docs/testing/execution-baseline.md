# Execution baseline and open gaps

**Date:** 25 October 2026. **Application baseline:** custom-date-range commit `8186393`, plus this testing-only change set. Production application/service/controller behaviour was not changed to make these tests pass.

## Original testing-pack evidence (commit96bdcf5)

| Check | Result / limit |
|---|---|
| Complete portable PHPUnit configuration (`phpunit.xml`) | Local427 tests/14,986 assertions PASS; native PHP CI job also PASS. Includes Unit, Feature and Integration, not MySQL-only tests |
| New executable foundation | 134 expanded tests: permission/employee/asset/file/portal unit cases plus HTTP/notes/workflow/route integration cases; included in the full result |
| Catalogue validation | 31 domains,208 designs:93 unit +115 integration;53 designs have exact method-level links, some partial |
| Source inventory | 41 test files, including the separately invoked MySQL class; counts are source declarations, not pass/coverage numbers |
| Route export | 454 declared routes with action/middleware metadata; no access or ownership guarantee implied |
| Portable Node checks | Catalogue consistency, period-control behaviour, module dashboard contracts and Blade structure; actual run recorded with final hand-off |
| Native MySQL 8 migrations + day/month/year SQL | **PASS in native GitHub CI run40176652907**; not executed in this sandbox, which has no native MySQL service |
| Browser/system journeys | Designed here, not executed end-to-end in this task; earlier task screenshots/checks are not presented as fresh executions |
| Line/branch/mutation coverage | Not measured locally; native CI completed the coverage command and uploaded Clover/JUnit artifacts. Artifact contents were not inspected here; no percentage claimed |

The sandbox has no native PHP/Composer installation. Executions used PHP8.4.25 through `@php-wasm/cli`3.1.60 and the locked repository dependency sources in ignored `vendor/`, with a test-only autoloader bootstrap. This is useful actual runtime evidence but not a substitute for a native Composer/PHP/MySQL run. CI installs the real locked dependencies via Composer on PHP8.4 and supplies Xdebug and MySQL separately. Both native jobs passed in [run40176652907](https://github.com/hardiskbohra/misspack-erp/actions/runs/40176652907), testing code commit96bdcf5. The run/job status was verified through the GitHub API; raw log download is blocked by this sandbox network policy.

Normal native command: `vendor/bin/phpunit -c phpunit.xml`. Sandbox equivalent used:

```sh
APP_ENV=testing PHP=8.4 /tmp/erp-test-tools/node_modules/.bin/php-wasm-cli \
  vendor/phpunit/phpunit/phpunit -c phpunit.xml --no-progress \
  --log-junit .work/full-suite.xml
```

Runtime logs and raw XML stay under ignored `.work/`; CI artifacts use their own storage. No customer dataset or generated vendor tree is committed.

## Legacy test-only corrections

The first full attempt exposed environment gaps and old assertions. These corrections retain and strengthen the underlying checks rather than changing financial production code:

| Old test problem | Correction and reason |
|---|---|
| Root example expected HTTP200 | Assert the actual documented redirect to `login`; root route deliberately redirects. |
| Cashflow party-column contract omitted office services | Include the existing `office_service_id` link; production already supports it. |
| Calendar helper treated1-based occurrence IDs as list indices | Compare normalized date values while adding an explicit `[1,2]` sequence-key assertion. Production documents sequence1 as first. |
| End-date test expected5December before a1December cutoff | Expect only5October/5November; the date ceiling is real, not an approximate month. |
| NPS expected50 for scores10 and5 | Expect0 (one promoter, one detractor); separately assert50 for10 and8 (one promoter, one passive). |
| Empty dimension array assumed passive despite high headline scores | Characterize current declared implementation: no weak dimension plus overall5/recommendation10 yields promoter. This does not bypass request-level minimum-answer validation. |
| Payslip fixture did not preload issuer addresses/banks | Set explicit in-memory relations; do not depend on absent tables or another test's organisation state. |
| Payslip equality required the same Carbon object identity | Assert equal paid-date values and keep strict equality for canonical document arrays. |
| Two in-memory unheaded cartons both had null IDs | Assign distinct fixture IDs, matching the stored-row domain; unheaded blocks now really are distinct. |
| Pure PHPUnit packaging test used framework-aware model collection | Boot the Laravel test case, while retaining explicitly loaded items and no business-row persistence. |

The XML now specifies an isolated DB, a fixed non-secret32-byte test key and512MB test memory budget. The complete PHP-WASM run required about313MB; smaller focused runs use much less. CI coverage collection may need a separate measured budget if its runner differs.

## Confirmed open accounting discrepancy

**IT-ASSET-002, not fixed or hidden:** using an in-memory asset with cost100000, residual5%, life5, purchase1Apr2026 and disposal30Sep2026, `AssetDepreciation::chargeForYear(...,'2026-27')` returns **95000**. The service's own disposal-prorating description implies **9526.03** (`19000 × 183 / 365`). The final-row residual adjustment also runs for early disposal. The probe executed the real service and did not persist any asset.

Accounting-policy signoff and a red/green regression are the next priority. See [tdd-playbook.md](tdd-playbook.md). A green suite does **not** mean the existing suite covers this defect, or that all208 planned cases passed.

## Remaining release gates

1. Keep the now-passing native MySQL migration/aggregation CI mandatory; no local native-MySQL execution is claimed.
2. Verify upgrade/rollback paths against representative prior schemas; SQLite scoped fixtures do not prove the full migration chain or MySQL semantics.
3. Real concurrent allocation/posting/conversion/numbering tests with overlapping native connections remain planned.
4. Full portal record/download/print/export isolation matrix remains planned beyond unit enablement and office/notes boundaries.
5. Full QC/packing/dispatch/closure and stale-evidence browser journeys remain planned beyond tested service execution and existing financial regressions.
6. Load/accessibility/responsiveness/print and backup/restore release checks require actual measured runs, not a test-design count.

## Final portable run

- **427 tests, 14,986 assertions: PASS** with `phpunit.xml` on PHP8.4.25 (PHP-WASM).
- Includes **134 new expanded portable tests**; the three MySQL data-provider cases are outside this count and unexecuted locally.
- Runtime25.026s; peak312.50MB in this sandbox. This is an observed test-run measurement, not an application performance SLA.
- `npm run test:contracts`: PASS — catalogue/method traceability, tooling self-checks,1764 period-control assertions,17 module-dashboard checks and14 Blade checks across244 templates.
- Route-inventory regeneration/check: PASS,454 declarations.
- Native PHP/Composer suite and disposable MySQL fresh-migration/aggregation jobs: PASS in the linked CI run.
- No local line-coverage percentage, inspected native assertion count or full-browser/system certification is asserted.


## Delivery receipt follow-up (25 October 2026)

The receiver-facing delivery receipt is a subsequent production view/presentation change, not part of the original testing-only baseline above. The current catalogue contains **212 designs** (94 unit,118 integration), **57 method-linked cases** and **44 PHPUnit files**. Existing planned cases and release gaps remain open.

- Latest complete portable run: **443 tests,15,093 assertions PASS** (Unit, Integration and Feature), PHP8.4.25 WASM; independently checked JUnit with zero failures/errors/skips.
- `npm run test:contracts`, shared PDF documents and project-workflow checks passed.
- Real Chromium/PyMuPDF print checks passed for own-company, vendor, discrepancy and60-line receipts; browser Print / Save as PDF only, not optional DomPDF or full end-to-end system journeys.
- Test-first failures, focused results, commands and limitations are recorded in [delivery-receipt-print.md](delivery-receipt-print.md). The original native CI links above do not certify this later change; its new branch CI is checked separately.


## Dashboard consolidation follow-up (25 October 2026)

Current catalogue: **216 designs** (95 unit,121 integration),61 linked designs and47 PHPUnit files. This follow-up consolidates existing module dashboards and removes duplicated overview projections; it does not certify every business question in the ERP.

- Complete portable suite: **471 tests,15,209 assertions PASS** (Unit, Integration and Feature), PHP8.4.25 WASM. New dashboard cases are included in that total.
- Browser verification: real Blade/fictional in-memory fixtures for executive overview and six modules at1440/900/390px, no document overflow or JavaScript exceptions; actual drawer/Select2 period controls and legacy-tab canonical navigation checked separately.
- Read-only monetary, date, permission, product/header cardinality, ageing and unit-separation tests documented in [dashboard-consolidation.md](dashboard-consolidation.md).
- A new native MySQL module concentration/trend reconciliation test is included in the separate MySQL configuration. Its CI result is checked after pushing; no local native MySQL execution is claimed, and the earlier CI links above do not certify this change.


## Module-only dashboards and visual contract follow-up (25 October 2026)

The previous overview retention is superseded: executive reporting and its links are removed; `/dashboard` redirects to the permission-filtered module directory. The empty-permission state is explicit. Shared `.core-card` styling and restored light/dark `--mc-card` tokens fix transparent analytical cards; no hardcoded white dark-mode override remains.

- Full portable Unit+Integration+Feature: **474 tests,15,216 assertions PASS**, PHP8.4.25 WASM.
- Browser:42 light/dark page-state checks across directory/six modules at three widths; actual white card backgrounds in light mode and canonical dark backgrounds, consistent card radius, no overflow/JS exceptions, real period controls and drawer Escape/focus restoration.
- Contracts:632 active module period assertions,19 module contracts and14 Blade checks (244 templates), plus catalogue/negative self-checks. Deleted overview scenarios are retired explicitly, not counted as retained coverage.
- Native CI is independently verified after push; no SQL or concurrency change/certification is claimed. See [dashboard-consolidation.md](dashboard-consolidation.md).


## Statement All time and currency drawer-filter follow-up (25 October 2026)

This evidence predates the later quick-filter cleanup on the statement list. The
updated drawer-only UI and browser script are documented in
[statement-list-filters.md](statement-list-filters.md); this historical browser
run does not verify the revised interactions.

Current catalogue:218 designs (95 unit,123 integration),63 method-linked designs
and48 PHPUnit files. These design counts are not measured coverage.

- Test-first failures reproduced the dropped `period=all`, INR-only default,
  missing currency quick filters, invalid currency handling, incorrect vendor
  debit/credit descriptions and final-day date-cast exclusion.
- Complete portable suite: **480 tests,15,277 assertions PASS**, PHP8.4.25 WASM,
  Unit+Integration+Feature; independently inspected JUnit.
- Chromium: actual statement filters and drawer at desktop/tablet/mobile widths;
  source statement75/design79 and all default contracts passed. Each monetary
  subtotal remains single-currency; all-currency grand totals are null.
- A native MySQL controller/reporting regression covers historical client/vendor
  data, separate currency totals and a closed one-day window. Native CI results
  are checked after pushing; local native execution is not claimed.
- See [statement-list-filters.md](statement-list-filters.md) for commands, scope
  and evidence. No live installation data was accessed or modified.


## Compact topbar follow-up (25 October 2026)

- Catalogue219 designs (95 unit,124 integration),64 linked designs,48 PHPUnit files.
- Actual red3 targeted failures, then full portable **483 tests/15,304 assertions PASS**
  on PHP8.4.25 WASM. Unit, Integration and Feature all included.
- Browser: light/dark module workspaces and directory at desktop/tablet/mobile;
  icon-only launchers, private Notes keyboard path, profile theme option, selected
  dates/currency in content, mobile reporting drawer and40px targets verified.
- Shared filter icon variant is opt-in and generated static CSS rebuilt. No SQL or
  arithmetic changes; native CI checked after push independently.
- See [compact-topbar.md](compact-topbar.md) for TDD, changed menu expectations and
  scope. Design counts are not measured runtime coverage.


## Statement print preview —25October2026

Test-first new-tab preview/download selection plus address/exact-date regressions:
Red5failures/6assertions, then follow-up2missing-helper errors/1missing-date failure;
Green8focused/71assertions. Full portable **491tests/15,376assertions PASS**.
The historical opening balance remains part of the monthly closing balance; no
accounting calculation or SQL changes. Default contracts and statements75/shared
PDF20/design79/UI24source guards pass. Actual Chromium/PyMuPDF proves popup and
filter/download interactions, unclipped complete amounts, three-line issuer
address, exact custom dates, embedded logo,12mmA4 bounds and73rows across3pages
with all rows and only one final closing total. See[statement-print-preview.md](statement-print-preview.md)
for commands, optional browser Save as PDF behaviour and local engine limits.
Updated inventory:221designs (96unit/125integration),66method-linked designs,
50test files,455declared routes; no runtime coverage percentage is implied.


## Searchable Select2 and print-filter design —25October2026

Central initializer Red for9/50option lists (Infinity instead of0); real browser
Red for missing30-option search and HTTP Red for missing standalone form assets.
Green8Node policy tests and7statement HTTP tests/79assertions. Full portable
**492tests/15,387assertions PASS**. Node tests run with the default contract gate.
Chromium153 verifies mouse/keyboard search across ordinary/multiple/dynamic,
modal/drawer controls at1440/900/390px light/dark, plus real statement filter
styling/date/currency/ageing submissions. Existing dashboard directory/six modules
and statement-list/print browser journeys pass; real A4 PDFs remain intact,
including73rows across3pages. See[searchable-selects.md](searchable-selects.md).
Catalogue223designs (97unit/126integration),67PHP-method-linked designs,50PHPtest
files. Source contracts and CSS fallback generation checked; native CI reported
independently after push. No schema, SQL, financial or permission changes.


## Statement header alignment refinement —25October2026

Print-only logo/title/period masthead followed by equal-sized aligned issuer and
client/vendor names. Header currency/direction chips removed, not monetary
currency or summary/closing direction. Numeric headings including Balance now
align with values. HTTP Red1failure/2assertions and real Chromium alignment Red
precede implementation; Green8statement integration tests/98assertions. Full
portable **493tests/15,406assertions PASS**. Real A4 PDF spans/image positions,
three address lines, full figures, once-only totals and73rows/3pages retained;
print header geometry and desktop/mobile preview checked in real Chromium.
See[statement-print-preview.md](statement-print-preview.md). Catalogue remains
223designs (97unit/126integration),67method-linked designs,50PHPtest files.


## Vendor KYC (25 October 2026)

- Genuine TDD evidence and operating/deployment notes: [vendor-kyc.md](vendor-kyc.md).
- Complete portable Unit + Integration + Feature: **516 tests / 15,649 assertions
  PASS** on PHP8.4.25 WASM; includes 23 new vendor KYC tests. Native MySQL tests
  remain a separate configuration/CI job, not included in that count.
- Real Chromium: shared client-style public wizard and office review at1440/390px;
  steps/validation/hidden navigation, drafts/file control/submit confirmation,
  private bank persistence, locked/revision/approved/error and checker/maker/reader
  states PASS. Approved client wizard regression PASS. Captured real HTTP Blade
  responses are served to the browser runner; not claimed as live-browser PHP E2E.
- Contracts and462-route inventory PASS; 234 designs/78 exact-method linked cases,
  54 PHP test files inventoried (includes native class; not measured code coverage).
- MySQL-specific regression now exercises JSON staging and competing InnoDB row
  locks through two connections, followed by approval and stale replay denial.
  Native CI status is verified after push; no local native MySQL claim.


## Vendor KYC review access revision (25 October 2026)

User explicitly removed maker/creator exclusion for all authorised vendor
managers, not just Admin. The same purchase.manage permission and submitted-state,
reason, version/lock and audit rules remain; read-only/employee/guest permissions
are unchanged. Unit, real HTTP and creator-controls tests went Red for the old
rule, then Green: **517 tests /15,656 assertions** in the full portable suite.
Real Chromium confirms creator and other-manager decision buttons, read-only
exclusion and existing desktop/mobile wizard behaviour. Contracts pass. See
[vendor-kyc.md](vendor-kyc.md); earlier separate-maker requirements are superseded.


## Indian vendor KYC documents and bank addresses (25 October 2026)

- Test-first mandatory GSTIN/account/IFSC and separately classified GST Certificate
  and PAN evidence for Indian final submission and approval; incomplete drafts
  and overseas submissions are exempt. Generic/foreign-owned/missing files do
  not satisfy compliance; saved proofs can be reused on resubmission.
- Optional Bank Address and Beneficiary Address flow through staged review,
  approval and office forms/details as nullable multiline text.
- Full portable Unit + Integration + Feature: **527 tests/15,765 assertions PASS**;
  focused vendor suite34/355. Native MySQL now checks typed Indian proofs, both
  address columns (including >255 characters), JSON and competing review locks.
- Actual responsive Chromium validation switching, required indicators, blocked
  confirmation, optional addresses and existing wizard/creator controls PASS.
  Contracts PASS;237 designs/81 linked cases,55 PHP test files;462 routes.
- See [vendor-kyc.md](vendor-kyc.md) for migration, acceptance, Red/Green and runtime
  evidence. Native CI status is checked separately after push; no local MySQL
  execution or exhaustive E2E/line-coverage claim is made.


## Audit register shared UI (25 October 2026)

- Replaced inline evidence popovers/raw pagination with the shared pager and
  one readonly modal outside the table. Primary search and filter trigger remain
  available at all breakpoints. Summary labels distinguish current-page counts.
- Genuine Red3 UI failures → Green4 HTTP/database tests/40 assertions; complete
  portable Unit + Integration + Feature **531 tests/15,805 assertions PASS**.
- Actual Chromium1440/900/390px light/dark: modal wrapping/scroll/viewport, focus
  trap/restoration, close/backdrop/Escape, row switching, shared pagination with
  full filter retention, one GET form, searchable drawer, hostile/empty states
  PASS. Captured actual HTTP pages served to browser; no live-browser PHP E2E claim.
- Contracts/permission-audit21/route462/diff PASS. No controller, SQL, permission,
  mutation/redaction or shared modal lifecycle changes. Native CI checked after
  push.238 designs/82 linked cases/56 PHP test files; not measured code coverage.
- Acceptance, reproduction and artifacts: [audit-register-ui.md](audit-register-ui.md).

## Public media, photo-first avatars and KYC textareas (25 October 2026)

- Genuine Red7 failures → focused Green10/61; full Unit + Integration + Feature
  **541 tests/15,866 assertions PASS**. Public disk fallback works without symlink;
  signed private storage has a separate endpoint and retains its signature gate.
- Shared photo-first component covers list/record/account/both shell menus/comment
  authors; edit saved/replacement/remove and broken-file initials verified. KYC
  multiline controls now share input base/focus/error appearance and vertical resize.
- Real Chromium1440/900/390 light/dark user surfaces and three-width KYC controls
  PASS using actual HTTP/JSON/image captures. Contracts249 templates, permission21/0,
  routes463 PASS. Optional legacy employee source checker has identical HEAD/current
  132 pass/1 unrelated pre-existing failure; no weakened assertion or regression.
- Catalogue242 designs/86 linked/59 test files. Local PHP WASM only; native PHP/MySQL
  CI checked after push. No measured coverage or live PHP browser E2E claim.
- See [media-avatar.md](media-avatar.md) for evidence, limits, reproduction and deployment.

## Direct detail-page user photo editing (25 October 2026)

- Red6 intended HTTP failures → detail/public-media Green12/131; full portable
  Unit + Integration + Feature **548 tests/15,953 assertions PASS**.
- Visible Edit photo action on all detail tabs for people.manage, with a scoped
  upload/preview/remove modal. Photo-only endpoint preserves unrelated fields,
  original file on failed storage and user/tab/year context; readers/staff/guests
  cannot mutate. Shared upload/persistence and avatar presentation reused.
- Real Chromium1440/900/390 light/dark PASS: focus lifecycle, preview, replace,
  remove/cancel/reset, invalid/no photo, permission hiding, native multipart,
  validation reopen and bounded layout. Existing media/KYC browser regressions PASS.
- Contracts250 templates/permission21/0/routes464 PASS;243 designs/87 linked cases/
  60 PHP test files. No live PHP/browser E2E or measured coverage claim. Serial
  PHP suites avoid fake-disk collisions. Native CI checked after push.
- Acceptance and evidence: [detail-photo.md](detail-photo.md).

## ERP error resilience follow-up (27 October 2026)

- Shipment gate regression: on the disposable strict MySQL 8.0.14 schema,
  temporarily reverting `summary` to `VARCHAR(255)` made **both** the dispatch
  and ordinary planning-save HTTP tests fail with SQLSTATE 22001 / MySQL 1406;
  restoring `TEXT` yielded **2 tests / 31 assertions PASS**. This is a local
  reproduction, not a production migration or an exhaustive ERP audit.
- Complete portable Unit + Integration + Feature, PHP 8.4.26, command
  `APP_ENV=testing APP_RUNNING_IN_CONSOLE=true php vendor/bin/phpunit -c phpunit.xml --no-progress --display-phpunit-notices`:
  **624 tests / 16,532 assertions PASS**, with one pre-existing PHPUnit notice:
  the `SalesInvoiceEmailTest::test_a_refused_send_is_logged_and_briefs_the_desk`
  transport mock has no configured expectations.
- Full native suite on disposable **MySQL 8.0.14 strict mode**, after the whole
  migration chain: `APP_ENV=testing APP_RUNNING_IN_CONSOLE=true DB_CONNECTION=mysql
  DB_SOCKET=<disposable-socket> DB_DATABASE=misspack_erp_test DB_USERNAME=root
  DB_PASSWORD='' CACHE_STORE=array SESSION_DRIVER=array php vendor/bin/phpunit
  -c phpunit.mysql.xml --no-progress --display-phpunit-notices`: **22 tests /
  215 assertions PASS**. The upgrade tests create and drop unique schemas and
  require CREATE/DROP DATABASE privileges. CI uses its separately configured
  MySQL 8.0 service; its result must be checked after pushing this commit.
- `npm run test:contracts` PASS (287 designs, 130 method-linked cases, 74 test
  files; 260 templates, 62 stylesheets); `APP_ENV=testing php
  tools/testing/export-routes.php --check` PASS (483 routes). Catalogue links
  and inventories describe source evidence, not measured coverage.
- Headless Chromium, using captured actual HTTP Blade/error responses and local
  assets with external network blocked: the safe error page and unconfirmed
  invoice history passed visible text/layout checks at 360/768/1440px in light
  and dark modes (12 states); the error link was keyboard focusable. The editable
  shipment form passed add/remove and submitted-form-data checks at the same
  widths, including the INR template under a USD header. These are browser DOM
  checks on captured fixtures, not live-browser PHP E2E or real mail delivery.
- Details, deployment/rollback precautions, known gaps and post-commit/external
  side-effect warnings: [erp-error-resilience.md](erp-error-resilience.md).

## Automatic rounding for new INR invoices (27 October 2026)

- Full portable Unit + Integration + Feature, PHP 8.4.26: **642 tests / 16,828
  assertions passed** in 46.9 seconds; the pre-existing PHPUnit notice on the
  invoice mail transport mock remains. Complete strict MySQL 8.0.14 suite on a
  disposable migrated database: **25 tests / 258 assertions passed** in 5.0 seconds.
  The two PHP suites ran serially; the native tests cover the HTTP writer, paise
  conversion and non-destructive migration plus guarded rollback.
- `npm run test:contracts`, the invoice module's **82** source checks,
  483-route inventory and `git diff --check` passed. The invoice source check's
  pre-existing false positive for the explicitly loaded client-account component
  was corrected without exempting undefined classes. The catalogue has **291**
  designs, **134** method-linked cases and **77** executable PHP test files;
  these are source/evidence counts, not measured coverage.
- Headless Chromium 153 exercised real login, live PHP/SQLite-backed invoice
  forms, create/edit persistence and responsive controls at **1440/768/390px**.
  Auto/manual, paise and Select2 boundaries and currency/type switches passed.
  No production database or real external delivery was used.
- Acceptance criteria, test-first evidence, exact commands and deployment/
  guarded rollback precautions: [invoice-auto-rounding.md](invoice-auto-rounding.md).


## Prior branch-head verification before the project-workflow retirement follow-up

The PR #10 update for head commit `dae08600deebb1d1edb24cd8b789a982b100b92c` reports a complete portable PHPUnit run of **956 tests / 23,332 assertions** (no failures and one existing mock-transport notice) and strict native MySQL 8.0.14 results of **77 tests / 782 assertions**. The corresponding push and pull-request GitHub Actions PHPUnit/MySQL jobs were reported successful: [push run](https://github.com/hardiskbohra/misspack-erp/actions/runs/45953509327) and [pull-request run](https://github.com/hardiskbohra/misspack-erp/actions/runs/45953515572). Both runs warned that `.work/*.xml` was absent, so no XML test artifacts were uploaded; the workflow also reported the Node 20 actions deprecation.

These are prior-commit results, recorded from the PR hand-off, not rerun or independently reproduced here. They do not certify the current uncommitted project-workflow changes. The test-design catalogue and source links remain design/evidence indexes, not runtime coverage claims.

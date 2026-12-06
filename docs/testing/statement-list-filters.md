# Statement list: period, party-type and currency filters

25 October 2026 acceptance (REQ-STATEMENT; IT-STATEMENT-004/005):

- The period selector in the shared filter drawer offers **All time** as an
  explicit `period=all` preset, clears both date bounds, and preserves search,
  party type and currency when applied. It must include historical client and
  vendor activity rather than silently fall back to this month.
- With no currency filter, list all party/currency accounts. Currency and party
  type are drawer controls in the same GET form as the period and visible search;
  there are no currency or party quick-filter chip rows.
- The removable applied-filter summary names active criteria. Removing currency,
  party type or the period keeps sibling filters; the period summary removes the
  paired date bounds together.
- Keep one row and one statement link per party/currency. Totals must be
  separated by currency; never add INR/USD/RMB etc into one monetary number.
  Counts can sum.
- Individual statement links preserve the selected period and their row's
  currency. Single-party statements, PDFs and shares remain single-currency.
- Include cashflow-only currency codes in the picker. Unsupported/array currency
  inputs receive validation errors, not a 500 or silent fallback.
- Verify rendered controls and real HTTP/database results before production
  changes; then desktop/mobile browser interaction, full portable
  Unit/Integration/Feature, source contracts and native MySQL reporting CI.
  Fixtures are disposable.

The original test-first red run found four HTTP regressions (the All time preset
was lost, default currency remained INR, currency choices were missing, and a
malformed currency was not validated). Fixture setup errors were corrected before
recording that behavioural red. All time looked like an opening-only account
because the page silently used This Month; the regression asserted zero opening
and historical movement for both party types.

## Implementation

- All time remains an explicit period value. Editing either date bound changes
  the period selection to Custom, so the preset cannot override an intentional
  date edit. Applied-filter removal retains sibling query values.
- The list defaults to all currencies; one-party statements, PDFs and shares
  remain single-currency. Each row/link keeps its own currency. The activity
  service explicitly accepts all, suppresses mixed-currency monetary aggregates
  and retains the legacy INR default for existing direct callers.
- Cards/footer show separate currency subtotals; counts refer to accounts rather
  than pretending multiple currency accounts are distinct people. All parties
  uses neutral debit/credit labels; vendor-specific headers identify
  debit/Paid and credit/Billed.
- The picker discovers currencies present only in cashflow. Selected currency
  applies to the visible sent-log rows as well. Invalid currency inputs use the
  ERP's existing web validation redirect/session error contract; no
  application-wide exception-format change was made.
- Date-based activity sources compare/store Y-m-d calendar dates, so date-cast
  midnight timestamps do not exclude the month's final day or hide last activity.
  October's expected 125 remains unchanged; 1 Nov 900 remains excluded. Native
  MySQL covers a same-day closed range independently.

## Historical verification (25 October 2026)

The following runtime evidence predates the drawer-only quick-filter cleanup.
The source/HTTP behaviours remain covered by the revised tests, but the former
quick-link browser interactions do **not** verify the current drawer UI. The
browser script below has been updated for the current form and should be rerun
before release.

- Six focused HTTP/database integration tests: **61 assertions PASS**. Finance
  permission middleware remained enabled; fixtures used real migrations in
  forced in-memory SQLite. Initial fixture-only errors were not counted as TDD
  red.
- Full portable Unit+Integration+Feature: **480 tests, 15,277 assertions PASS**
  on PHP 8.4.25 WASM; JUnit separately checked for zero errors/failures/skips.
- `npm run test:contracts`: catalogue freshness/negative tests, 632 active module
  period assertions, 19 dashboard contracts and 14 Blade checks (245 templates).
  `node tools/checks/statement-check.cjs`: **75 checks PASS**;
  `node tools/checks/design-check.cjs`: **79 checks PASS**.
- Chromium 153 at 1440/900/390px: actual interactions with the former All time,
  currency and party controls, search, custom-date switching, Escape close,
  overflow and JavaScript errors. This does not certify the new drawer-only
  controls until the updated script is run.
- Native MySQL regression added to `MySqlReportingTest`: historical client and
  vendor rows, separate USD/RMB subtotals, null mixed total and inclusive same-day
  dates. No concurrency or FX conversion certification is claimed.

### Reproduce current browser checks

```sh
APP_ENV=testing php tools/testing/render-statement-list.php .work/statement-list
CHROMIUM_EXECUTABLE_PATH=/path/to/chromium \
  node tools/checks/statement-list-browser.cjs .work/statement-list
```

Requires development Composer dependencies and `playwright-core`; `NODE_PATH` may
point to a temporary install. Fixtures refuse non-testing environments and force
SQLite :memory:. Generated HTML/screenshots/JUnit remain in ignored `.work/`.

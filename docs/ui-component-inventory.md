# UI component inventory

This is an inventory of reusable UI already present in the project, not a claim that every component in the roadmap is finished. **Shared** means there is a reusable implementation; **Partial** means it exists in one or more screens but is not yet a common component; **Gap** means it is a candidate for the future UX guideline and has no dependable shared implementation. Update this inventory whenever a component is promoted, added, or retired.

New views should prefer `core-*` classes. Existing `master-*`, `cf-*`, `cp-*`, `cpa-*`, `ship-*`, `pd-*`, and other page namespaces are compatibility adapters.

## Layout

| Component | Status | Current implementation |
| --- | --- | --- |
| App shell | Shared | `layouts.app`, `.sidebar`, `.main-wrap`, `.page-content`; `public/assets/css/app-layout.css` |
| Sidebar | Shared | `.sidebar`, `.sidebar-item`, `.sidebar-nav`; `app-layout.css` |
| Mini sidebar | Partial | Admin `.sidebar-collapsed` and portal icon rail at 992–1199px, with a tablet/mobile drawer below; `app-layout.css`, `app-layout.js`, `client-portal-workspace.css`, `resources/css/layout/responsive.css` |
| Topbar | Shared | `.topbar`, `.topbar-title`, `.topbar-actions`; `app-layout.css` |
| Breadcrumb | Partial | `.master-breadcrumb`, module-specific breadcrumb headers |
| Page header | Shared | `.master-header`, `.cf-header`, `.cp-page-head`; normalize through `components/cards.css` and `layout/page.css` |
| Page footer | Gap | No general application page-footer component |
| Section header | Shared | `.master-section-title`, `.cf-section-title`, `.cp-section-heading` |

## Navigation

| Component | Status | Current implementation |
| --- | --- | --- |
| Topbar quick menu | Shared | `layouts.partials.quick-menu`; permission-filtered frequent modules reuse sidebar destinations and the shared portaled dropdown in `app-layout.js`. Supports arrow keys, Home/End, Escape and Tab, with an icon-only trigger on smaller screens. |
| Sidebar menu | Shared | `.sidebar-nav`, `.sidebar-item`; portal uses `.cp-nav` / `.cp-nav-link` |
| Nested menu | Partial | Menu groups and active items exist; no consistent nested disclosure contract |
| Tabs | Shared | `.master-tabs` / `.master-tab`; Cashflows `.cf-tabs` / `.cf-tab`; core aliases in `components/tabs.css` |
| Stepper | Partial | Shipment tracking and project workflow control steppers are page-specific (`shipments.css`, `projects.css`) |
| Pagination | Shared | Laravel paginator partial and `.master-pagination` / `.cp-pagination`; `resources/views/components/pagination.blade.php` |
| Secondary navigation | Partial | Record tabs and portal sub-navigation, no standalone shared secondary-nav component |

## Data views

| Component | Status | Current implementation |
| --- | --- | --- |
| Standard table | Shared | `.core-table`, `.master-table`, `.cp-table`; wrappers keep horizontal scrolling outside the table |
| Comfortable table | Shared | One row rhythm for every table (`padding: 14px 16px` on the table family in `components/tables.css`); the mobile card keeps its own spacing below 768px |
| Grouped table | Partial | Sectioned lists/subtotals exist in Cashflows and reports; no general grouped-table API |
| Sortable table | Partial | Some lists sort via query controls; no shared accessible sort-header component |
| Filterable table | Shared | Primary search stays visible; criteria live in the shared, theme-aware right drawer, and applied criteria appear in a removable summary that preserves sibling query values |
| Selectable table | Partial | `.master-list-pick` and bulk controls on some lists; not available on every data table |
| Table controls | Removed | The list toolbar carries the module's own actions only; the reader-local row-height and column-visibility controls were removed ERP-wide — see `docs/ui-design-guidelines.md` |
| Saved views | Shared | Named filter sets are stored per user and module in `saved_views` (`app/Services/SavedViews.php`) and rendered by the `.master-list-saved*` chrome in the list toolbar; clients, shipments, cashflows, sales invoices and vendors use the same store |
| Server-side pagination | Shared | Laravel paginator/query pagination in module controllers and shared view partial |
| Grid view | Partial | Product/catalogue and portal cards; not a general table/grid switch |
| List view | Shared | `.master-list` list chrome for the administrative index pages |
| Kanban | Partial | Tasks board `.master-board`, `.master-column`, `.master-task-card`; behavior and card content are task-specific |
| Timeline | Partial | `.timeline`, `.pd-timeline`, `.ship-track`; shared visual baseline, distinct business markup |
| Master-detail | Shared | Shipment, client, user, project and other show/detail screens use the master-detail card/tab patterns |

## Cards

| Component | Status | Current implementation |
| --- | --- | --- |
| KPI card | Shared | `.master-stat`, `.cf-stat`, `.cp-stat`; semantic icon accents and neutral surfaces |
| KPI trend card | Gap | No common trend/delta KPI card |
| Unallocated advance rail | Shared | `cashflows.partials.unallocated-party-alert` and `master-detail.css`; a bounded-height horizontal strip of keyboard-accessible entry cards, with all allocation links and currency-wise totals preserved. |
| Summary card | Partial | `.master-info`, statement summaries, report totals; semantics vary by module |
| Product card | Partial | Product grid and client-portal catalogue card styles |
| Project card | Partial | Project list/show and client portal project cards |
| Vendor card | Partial | Vendor pages use master card and vendor-specific summary patterns; the record adds payables/ageing, six-month spend bars and an activity trail built from the same shared cards |
| Activity card | Gap | Timeline entries exist; no shared activity card/feed component |
| Alert card | Partial | Semantic alerts exist; informational callout and alert-card hierarchy are not fully standardized |

## Forms

| Component | Status | Current implementation |
| --- | --- | --- |
| Text | Shared | `.core-text-input`, `.master-input` |
| Number | Shared | Native number input with shared field styles |
| Currency | Partial | Money helpers and currency-prefixed/amount controls in finance modules |
| Client account summary | Shared | `clients.partials.account-summary`, `ClientAccountSummary`, and `invoice-client-account.js`; client profile and PI/invoice picker share all-time, per-currency invoice values, net payments, balances and unapplied credits. Selection fetches fresh figures with stale-response protection; never applies an advance automatically. |
| Allocation payment position | Shared | `cashflows.partials.document-payment-summary` and `cashflow-document-balance.js`; both allocation dialogs show saved document-currency total, paid and balance on selection, with canonical eager-loaded ledger sums and explicit order advance capacity |
| Select | Shared | `.core-select`, `.master-select` |
| Multi-select | Partial | Select2 multi-select on selected screens; not an app-wide default |
| Search select | Shared | Select2 theme and shared select initialization |
| Date | Shared | Native date/Flatpickr integrations with shared form styles |
| Date range | Partial | Date-from/to filters, statement and report-specific components |
| Time | Partial | Native time/date-time fields, no shared time-range component |
| File | Shared | Native file fields and upload controls in module forms |
| Image upload | Partial | Product, shipment, vendor, and portal upload flows are page-specific |
| Rich text | Gap | No reusable rich-text editor component found |
| Checkbox | Shared | `.master-check` and core checkbox styles |
| Radio | Partial | Native radios in module forms, no shared radio-card group; a pick-one-of-few question that fits a pill wears the shared `.master-choice-chip` group |
| Toggle | Partial | Theme toggle and shipment visibility switch; no general setting-toggle API |
| Tags | Partial | Badges and Select2 tags on some screens; no common editable tag input |
| Quantity + unit | Partial | Product/shipment line-item controls; no shared quantity-unit component |

## Feedback

| Component | Status | Current implementation |
| --- | --- | --- |
| Toast | Shared | `MasterAlert.toast` and client-portal flash/toast styles |
| Alert | Shared | `.master-alert`, `.cf-alert`, `.cp-alert`, validation/error styling |
| Confirmation | Shared | `MasterAlert` confirmation dialogs and `data-confirm` handling |
| Empty state | Shared | `.master-list-empty`, `.master-empty-state`, `.cp-empty` variants |
| Error state | Partial | Validation and page-level error states; no universal error-page component |
| Loading | Gap | No app-wide loading-state contract |
| Skeleton | Gap | No skeleton components found |
| Progress | Partial | Upload/step/progress displays exist in domain flows; no general progress component |

## Overlay

| Component | Status | Current implementation |
| --- | --- | --- |
| Modal | Shared | `.master-modal`, `.master-modal-card`; Projects and client-document variants are compatibility adapters |
| Drawer | Shared | `<x-drawer>` plus `master-drawer.js` provides theme-aware, responsive panels, focus trapping, Escape/backdrop/close handling, and focus restoration; vendor/project quick details and module filter panels demonstrate the pattern |
| Dashboard reporting period | Shared | Overview and module `<x-drawer>` panels reveal the matching controls immediately with native or Select2 events; Custom date range uses required From/To dates, inclusive server-validated bounds, retained selections and one explicit Apply. Hidden date inputs are disabled, and module navigation preserves the custom dates. |
| Dropdown | Shared | `.master-dropdown`, user-menu and Select2 dropdowns |
| Popover | Partial | Tooltips and anchored helper patterns exist; no shared popover primitive |
| Tooltip | Shared | `master-tooltips.js` promotes native `title` text into the themed `.ui-tooltip` surface across office, portal and public layouts; supports hover, keyboard focus, Escape, viewport positioning and dynamic content |
| Context menu | Gap | No common context-menu component found |

## Business components

| Component | Status | Current implementation |
| --- | --- | --- |
| Price ladder | Shared, domain-specific | Product price ladders and price-calculator grid (`products.css`, `price-calculator.css`) |
| Payables ageing | Partial | Vendor module only: `.vendor-ageing` is one hairline-divided strip of five age cells over the ledger's settled open bills, each late cell badged; there is no shared ageing component for other modules to reuse yet |
| Bulk row actions | Partial | The shared `.master-list-bulk` bar and the `form` attribute carry vendor status changes; sales invoices uses its own script for the same pattern |
| Payment summary | Partial | Invoice, portal, and Cashflow payment summaries use separate markup |
| Invoice summary | Partial | Sales invoice show/list and portal invoice detail cards |
| Shipment tracker | Shared, domain-specific | Shipment detail tracker plus public tracking/stepper (`shipments.css`, `shipment-public.css`) |
| Project timeline | Partial | Project activity/workflow control chronology and client-portal timeline (`projects.css`, `client-portal-project-show.css`) |
| Workflow control tracker | Shared, domain-specific | Project workflow control stepper and editor (`projects.css`) |
| Activity feed | Gap | Chronological entries exist, but no normalized event/feed API or component |
| Document attachment | Shared, domain-specific | Master, vendor, project, shipment, and portal attachment cards/grids |
| Approval flow | Partial | Client KYC review/approval states; no reusable multi-step approval flow |
| Audit log | Gap | No shared audit-log view component found |

## Architecture follow-up

The inventory records what exists today. The shared responsive contract lives in `resources/css/layout/responsive.css`: use `.ui-mobile-secondary` for genuinely optional tablet/phone details and `.ui-mobile-cards` plus `data-label` for labelled mobile rows. Keep core actions and required data visible. Every table keeps the one comfortable row rhythm declared in `resources/css/components/tables.css`; there is no per-table height or column preference to opt into. Use `<x-drawer>`, `<x-filter-trigger>`, and the shared `data-drawer-*` API for keyboard-accessible quick details and module filter panels; keep primary search visible and show active filters in a removable summary below the form. See `docs/ui-design-guidelines.md` for usage rules. The detailed UX guideline should specify when to choose each pattern, interaction and keyboard behavior, empty/loading/error states, responsive transformations, and content rules. It should not create a second visual token or component API.

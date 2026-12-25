/* Shared drawer and DataTable behavior contracts. No dependencies required. */
'use strict';

const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (relative) => fs.readFileSync(path.join(ROOT, relative), 'utf8');
const checks = [];
const check = (name, ok, detail = '') => checks.push([name, Boolean(ok), detail]);

const drawerView = read('resources/views/components/drawer.blade.php');
const filterTrigger = read('resources/views/components/filter-trigger.blade.php');
const drawerCss = read('resources/css/components/drawers.css');
const dropdownCss = read('resources/css/components/dropdowns.css');
const elevationCss = read('resources/css/tokens/elevation.css');
const drawerJs = read('public/assets/js/master-drawer.js');
const vendorView = read('resources/views/vendors/index.blade.php');
const projectView = read('resources/views/projects/index.blade.php');
const adminLayout = read('resources/views/layouts/app.blade.php');
const portalLayout = read('resources/views/client_portal/layouts/app.blade.php');
const appLayoutJs = read('public/assets/js/app-layout.js');
const listJs = read('public/assets/js/master-list.js');
const tableCss = read('resources/css/components/tables.css');
const formCss = read('resources/css/components/forms.css');
const legacyFormCss = read('public/assets/css/master-form.css');
const responsiveCss = read('resources/css/layout/responsive.css');
const tooltipCss = read('resources/css/components/tooltips.css');
const tooltipJs = read('public/assets/js/master-tooltips.js');
const designAssets = read('resources/views/layouts/partials/design-system-styles.blade.php');
const inventory = read('docs/ui-component-inventory.md');

check('the shared drawer is an accessible labelled dialog',
    /role="dialog" aria-modal="true"/.test(drawerView)
    && /aria-labelledby="\{\{ \$id \}\}-title"/.test(drawerView)
    && /data-drawer-layer hidden aria-hidden="true"/.test(drawerView));
check('the shared filter trigger names its drawer and announces the active count',
    /data-drawer-open="\{\{ \$drawer \}\}"/.test(filterTrigger)
    && /aria-haspopup="dialog"/.test(filterTrigger)
    && /aria-controls="\{\{ \$drawer \}\}"/.test(filterTrigger)
    && /aria-expanded="false"/.test(filterTrigger)
    && /active ' \./.test(filterTrigger)
    && /core-filter-count/.test(filterTrigger));
check('drawer behavior supports Escape, backdrop, close controls, and focus return',
    /event\.key === 'Escape'/.test(drawerJs)
    && /event\.key !== 'Tab'/.test(drawerJs)
    && /data-drawer-close/.test(drawerJs)
    && /trigger\.focus\(\)/.test(drawerJs)
    && /focusables/.test(drawerJs));
const safeHrefBody = drawerJs.match(/function safeHref\(value\) \{([\s\S]*?)\n    \}/);
check('drawer dynamic content is text-bound and rejects unsafe URL schemes',
    /node\.textContent = value/.test(drawerJs)
    && Boolean(safeHrefBody)
    && /https\?:\\\/\\\//.test(safeHrefBody?.[1] || '')
    && /mailto:/.test(safeHrefBody?.[1] || '')
    && /tel:/.test(safeHrefBody?.[1] || '')
    && /return ''/.test(safeHrefBody?.[1] || ''));
check('drawer surfaces use shared theme tokens and respect reduced motion',
    /background: var\(--ui-card-surface\)/.test(drawerCss)
    && /border: 1px solid var\(--ui-border\)/.test(drawerCss)
    && /prefers-reduced-motion/.test(drawerCss));
const zLayers = Object.fromEntries([...elevationCss.matchAll(/--ui-z-(dropdown|drawer|modal|toast|select):\s*(\d+)/g)]
    .map(([, name, value]) => [name, Number(value)]));
check('right drawers cover page popovers while remaining below modals and toasts',
    zLayers.drawer > zLayers.dropdown && zLayers.drawer < zLayers.modal && zLayers.modal < zLayers.toast);
check('Select2 options remain usable above right drawers and modal dialogs',
    zLayers.select > zLayers.drawer && zLayers.select > zLayers.modal
    && /body\[data-ui-shell\]\s+\.select2-dropdown\s*\{[^}]*z-index:\s*var\(--ui-z-select/.test(dropdownCss));
check('native titles are promoted to one custom tooltip across every design-system surface',
    /master-tooltips\.js/.test(designAssets)
    && /removeAttribute\('title'\)/.test(tooltipJs)
    && /dataset\.uiTooltip/.test(tooltipJs)
    && /MutationObserver/.test(tooltipJs));
check('the shared tooltip is safe, keyboard accessible and viewport positioned',
    /textContent = text/.test(tooltipJs)
    && /role', 'tooltip'/.test(tooltipJs)
    && /focusin/.test(tooltipJs)
    && /event\.key === 'Escape'/.test(tooltipJs)
    && /aria-describedby/.test(tooltipJs)
    && /getBoundingClientRect/.test(tooltipJs));
check('the custom tooltip is themed, non-intercepting and motion considerate',
    /background:\s*var\(--ui-text\)/.test(tooltipCss)
    && /color:\s*var\(--ui-card-surface\)/.test(tooltipCss)
    && /pointer-events:\s*none/.test(tooltipCss)
    && /width:\s*max-content/.test(tooltipCss)
    && !/inset:\s*auto\s+auto\s+0\s+0/.test(tooltipCss)
    && /prefers-reduced-motion/.test(tooltipCss));
check('drawer field rows stay top-aligned and collapse to one column on phones',
    /align-content:\s*start/.test(drawerCss)
    && /grid-template-columns:\s*repeat\(2,\s*minmax\(0,\s*1fr\)\)/.test(drawerCss)
    && /grid-template-columns:\s*minmax\(0,\s*1fr\)/.test(drawerCss));
check('form labels use the field gap without stacked legacy margins',
    /\.master-label\s*\{\s*display:\s*block;\s*margin:\s*0;/.test(legacyFormCss)
    && /\.master-field\s*\{[^}]*gap:\s*7px/.test(legacyFormCss)
    && /body\[data-ui-shell\] \.master-field > \.master-label\s*\{\s*margin:\s*0;/.test(formCss));
check('admin and portal layouts both load the shared drawer behavior',
    /assets\/js\/master-drawer\.js/.test(adminLayout)
    && /assets\/js\/master-drawer\.js/.test(portalLayout));
const responsiveStateStart = appLayoutJs.indexOf('function applyResponsiveState()');
const responsiveStateEnd = appLayoutJs.indexOf('\n        if (sidebarToggle)', responsiveStateStart);
const responsiveState = responsiveStateStart >= 0 && responsiveStateEnd > responsiveStateStart
    ? appLayoutJs.slice(responsiveStateStart, responsiveStateEnd)
    : '';
check('the active route is revealed inside the shared sidebar scroll area',
    /function keepActiveSidebarItemVisible\(\)/.test(appLayoutJs)
    && /document\.querySelector\('\.sidebar-nav'\)/.test(appLayoutJs)
    && /nav\.querySelector\('\.sidebar-item\.active'\)/.test(appLayoutJs)
    && /nav\.scrollTop -= clippedAtTop/.test(appLayoutJs)
    && /nav\.scrollTop \+= clippedAtBottom/.test(appLayoutJs)
    && /keepActiveSidebarItemVisible\(\)/.test(responsiveState));
check('vendor and project indexes provide a quick-detail drawer example',
    /data-drawer-open="vendorQuickDetails"/.test(vendorView)
    && /<x-drawer id="vendorQuickDetails"/.test(vendorView)
    && /data-drawer-open="projectQuickDetails"/.test(projectView)
    && /<x-drawer id="projectQuickDetails"/.test(projectView));

const filterDrawerPages = [
    'resources/views/notes/index.blade.php',
    'resources/views/clients/index.blade.php',
    'resources/views/users/index.blade.php',
    'resources/views/office_services/index.blade.php',
    'resources/views/vendors/index.blade.php',
    'resources/views/leads/index.blade.php',
    'resources/views/projects/index.blade.php',
    'resources/views/tasks/index.blade.php',
    'resources/views/products/index.blade.php',
    'resources/views/shipments/index.blade.php',
    'resources/views/sales_invoices/index.blade.php',
    'resources/views/cashflows/index.blade.php',
    'resources/views/cashflows/recurring/index.blade.php',
    'resources/views/cashflows/documents.blade.php',
    'resources/views/cashflows/statements.blade.php',
    'resources/views/cashflows/statement-show.blade.php',
    'resources/views/cashflows/reports.blade.php',
    'resources/views/assets/index.blade.php',
    'resources/views/clients/partials/statement.blade.php',
    'resources/views/clients/portal-support/index.blade.php',
    'resources/views/client_portal/attachments/index.blade.php',
    'resources/views/client_portal/payments/index.blade.php',
    'resources/views/client_portal/support/index.blade.php',
    'resources/views/client_portal/statements/index.blade.php',
    'resources/views/client_portal/products/index.blade.php',
];
const missingFilterDrawers = filterDrawerPages.filter((file) => {
    const source = read(file);
    const hasFilterControl = source.includes('<x-filter-trigger') || source.includes('<x-list-filter-actions');
    return ! hasFilterControl || ! source.includes('<x-drawer');
});
check('module filters use the shared right drawer across office and portal screens',
    missingFilterDrawers.length === 0,
    missingFilterDrawers.join(', '));

const listTopbarPages = [
    'resources/views/assets/index.blade.php',
    'resources/views/cashflows/index.blade.php',
    'resources/views/cashflows/documents.blade.php',
    'resources/views/cashflows/reports.blade.php',
    'resources/views/cashflows/statements.blade.php',
    'resources/views/cashflows/recurring/index.blade.php',
    'resources/views/feedback/index.blade.php',
    'resources/views/notes/index.blade.php',
    'resources/views/office_services/index.blade.php',
    'resources/views/packaging_lists/index.blade.php',
    'resources/views/projects/index.blade.php',
    'resources/views/purchase_invoices/index.blade.php',
    'resources/views/sales_invoices/index.blade.php',
    'resources/views/shipments/index.blade.php',
    'resources/views/users/index.blade.php',
    'resources/views/vendors/index.blade.php',
    'resources/views/office_alerts/centre.blade.php',
    'resources/views/stock/index.blade.php',
    'resources/views/stock/counts/index.blade.php',
    'resources/views/audit/index.blade.php',
    'resources/views/leads/index.blade.php',
    'resources/views/products/index.blade.php',
    'resources/views/tasks/index.blade.php',
];
const listFilterActionsView = read('resources/views/components/list-filter-actions.blade.php');
const searchFormAssociations = (listFilterActionsView.match(/form="\{\{ \$formId \}\}"/g) || []).length;
const brokenListTopbars = listTopbarPages.filter((file) => {
    const source = read(file);
    const component = source.match(/<x-list-filter-actions\b([\s\S]*?)\/>/);
    const pageActionsStart = source.indexOf("@section('page-actions')");
    const pageActionsEnd = source.indexOf('@endsection', pageActionsStart);
    if (! component || (source.match(/<x-list-filter-actions\b/g) || []).length !== 1
        || !source.includes("@section('page-actions-class', 'topbar-page-actions--filters')")
        || pageActionsStart < 0 || pageActionsEnd <= pageActionsStart
        || component.index < pageActionsStart || component.index > pageActionsEnd) return true;
    const formId = component[1].match(/\bform-id="([^"]+)"/);
    const drawerId = component[1].match(/\bdrawer="([^"]+)"/);
    if (!formId || !drawerId) return true;
    const formOpenings = [...source.matchAll(/<form\b[^>]*>/g)]
        .filter(match => match[0].includes('id="' + formId[1] + '"'));
    const drawerOpenings = [...source.matchAll(/<x-drawer\b[^>]*>/g)]
        .filter(match => match[0].includes('id="' + drawerId[1] + '"'));
    if (formOpenings.length !== 1 || drawerOpenings.length !== 1
        || !/method="GET"/.test(formOpenings[0][0])) return true;
    const formOpen = formOpenings[0];
    const drawerOpen = drawerOpenings[0];
    const formEnd = source.indexOf('</form>', formOpen.index + formOpen[0].length);
    const drawerInsideForm = drawerOpen.index > formOpen.index && drawerOpen.index < formEnd;
    const hasSearch = /\bsearch-name="[^"]+"/.test(component[1]);
    return !drawerInsideForm
        || (hasSearch && !/:search-value="/.test(component[1]))
        || (hasSearch && (!listFilterActionsView.includes('type="search"')
            || !listFilterActionsView.includes('name="{{ $searchName }}"')
            || !listFilterActionsView.includes('value="{{ $searchValue }}"')
            || searchFormAssociations !== 2));
});
check('topbar searches and drawers submit through each list’s own GET form',
    brokenListTopbars.length === 0,
    brokenListTopbars.join(', '));

const taskView = read('resources/views/tasks/index.blade.php');
const taskDrawerStart = taskView.indexOf('<x-drawer id="taskFiltersDrawer"');
const taskDrawerEnd = taskView.indexOf('</x-drawer>', taskDrawerStart);
const taskDrawer = taskDrawerStart >= 0 && taskDrawerEnd > taskDrawerStart
    ? taskView.slice(taskDrawerStart, taskDrawerEnd)
    : '';
check('task scope and completion controls stay with the rest of the task filters',
    ['scope', 'category', 'status', 'priority', 'show_completed', 'assignee_id']
        .every(name => taskDrawer.includes('name="' + name + '"'))
    && /name="search"/.test(taskView.slice(0, taskDrawerStart)));

const statementFilterContracts = [
    ['resources/views/clients/partials/statement.blade.php', 'clientStatementFiltersDrawer', ['period', 'date_from', 'date_to', 'currency']],
    ['resources/views/client_portal/statements/index.blade.php', 'portalStatementFiltersDrawer', ['period', 'date_from', 'date_to', 'currency']],
    ['resources/views/cashflows/statement-show.blade.php', 'statementDetailFiltersDrawer', ['period', 'date_from', 'date_to', 'currency']],
    ['resources/views/cashflows/partials/statement-print-filters.blade.php', 'statementPrintFilters', ['period', 'date_from', 'date_to', 'currency', 'ageing']],
    ['resources/views/cashflows/statements.blade.php', 'statementListFiltersDrawer', ['date_from', 'date_to', 'currency']],
];
const statementFiltersStayInDrawers = statementFilterContracts.every(([file, drawerId, fields]) => {
    const source = read(file);
    const start = source.indexOf('<x-drawer id="' + drawerId + '"');
    const end = source.indexOf('</x-drawer>', start);
    if (start < 0 || end <= start) return false;
    const drawer = source.slice(start, end);
    return fields.every(name => drawer.includes('name="' + name + '"'));
});
check('statement period and date/currency filters remain together in their drawers',
    statementFiltersStayInDrawers);
const clientStatementView = read('resources/views/clients/partials/statement.blade.php');
const statementShowView = read('resources/views/cashflows/statement-show.blade.php');
const documentsView = read('resources/views/cashflows/documents.blade.php');
const statementPrintView = read('resources/views/cashflows/partials/statement-print-filters.blade.php');
check('statement preview retains filtered PDF download and document-pack downloads remain available',
    /cashflows\.statements\.pdf/.test(clientStatementView)
    && /Download PDF/.test(clientStatementView)
    && /cashflows\.statements\.print/.test(statementShowView)
    && /target="_blank"/.test(statementShowView)
    && !/cashflows\.statements\.pdf/.test(statementShowView)
    && /cashflows\.statements\.pdf/.test(statementPrintView)
    && /\$documentQuery/.test(statementPrintView)
    && /data-drawer-open="statementPrintFilters"/.test(statementPrintView)
    && /cashflows\.documents\.pack/.test(documentsView)
    && /Download pack/.test(documentsView));

/* Table geometry and column visibility are not the reader's to change any
   more: one comfortable rhythm for every table in the ERP, and the columns the
   controller sends. The toolkit is behaviour — navigation and the pinned-header
   shadow — and the sheets keep no switch to style. */
const listExports = (listJs.match(/return \{[\s\S]*?\};/) || [''])[0];
check('the table toolkit carries behaviour, not geometry',
    /rowNavigation: rowNavigation/.test(listExports)
    && /gridShadow: gridShadow/.test(listExports)
    && (listExports.match(/:\s*[a-zA-Z]+/g) || []).length === 2
    && !/createColumnChooser|createDensityControl|tableSettings|DENSITIES|localStorage/.test(listJs));
check('one comfortable rhythm for every table, with no switch and no variants',
    (tableCss.match(/padding: 14px 16px/g) || []).length === 2
    && !/\[data-density|core-table-density|core-column-chooser|core-table-toolbar|data-column-hidden/
        .test(tableCss + responsiveCss));
check('the responsive contract keeps the mobile-card rules and the tablet reductions',
    /@media screen and \(min-width: 768px\) and \(max-width: 991px\)[\s\S]*?ui-mobile-secondary/.test(responsiveCss)
    && /td\.ui-mobile-secondary/.test(responsiveCss));

const viewFiles = [];
function walk(directory) {
    for (const entry of fs.readdirSync(path.join(ROOT, directory), { withFileTypes: true })) {
        const relative = path.join(directory, entry.name);
        if (entry.isDirectory()) walk(relative);
        else if (entry.isFile() && entry.name.endsWith('.blade.php')) viewFiles.push(relative);
    }
}
walk('resources/views');
/* Every table preference hook is gone with the controls that used them, so a
   listing cannot opt into a switch that no longer exists. */
const tableHooks = viewFiles.flatMap((file) => {
    const source = read(file);
    return [...source.matchAll(/data-table-(?:settings|key|density)/g)].map((match) => [match[0], file]);
});
check('no listing opts a table into a preference that no longer exists',
    tableHooks.length === 0,
    tableHooks.map(([hook, file]) => `${hook} (${file})`).join(', '));
check('the component inventory lists the shared drawer and no removed switch',
    /\| Drawer \| Shared \|/.test(inventory)
    && !/Column chooser/i.test(inventory)
    && !/Table density/i.test(inventory)
    && !/density/i.test(inventory));

let failures = 0;
for (const [name, ok, detail] of checks) {
    console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${name}${ok || !detail ? '' : ` — ${detail}`}`);
    if (!ok) failures++;
}
console.log(`\nui components: ${checks.length - failures} passed, ${failures} failed`);
if (failures) process.exitCode = 1;

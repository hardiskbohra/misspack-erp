/* ==========================================================================
   LIST CHECK — the listing page's standards
   --------------------------------------------------------------------------
   Run:  node tools/checks/list-check.cjs
   No dependencies. Exits non-zero on failure.

   A list page is where an operator spends the day, so the things that make it
   usable are worth guarding: one primary action, one toolbar geometry, money
   that lines up, badges that can be read in both themes, a row you can click,
   an empty state with a way out, and no inline styling drifting the page away
   from the shared vocabulary.

   The colour rules are derived from the model: every status in
   Shipment::statusOptions() must have a tint and a dark-theme foreground, so
   adding a status without colours fails here instead of printing an
   unstyled pill.
   ========================================================================== */
'use strict';

const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');
const VIEW = path.join(ROOT, 'resources/views/shipments/index.blade.php');
const CSS = path.join(ROOT, 'public/assets/css/shipments.css');
/* the list chrome is shared: applied strip, pinned grid, the mobile card,
   divider row, totals row and empty state live here so
   every module list is the same surface. Row geometry is the table contract's
   (components/tables.css): one comfortable rhythm, no switch, no variants. */
const LIST_CSS = path.join(ROOT, 'public/assets/css/master-list.css');
const CASHFLOW_VIEW = path.join(ROOT, 'resources/views/cashflows/index.blade.php');
/* the archive is the second table of the same module: same shell, its own
   columns, and it has to hold its grid for the same reason */
const DOCUMENTS_VIEW = path.join(ROOT, 'resources/views/cashflows/documents.blade.php');
const CASHFLOW_CSS = path.join(ROOT, 'public/assets/css/cashflows.css');
const JS = path.join(ROOT, 'public/assets/js/shipments.js');
const LAYOUT_JS = path.join(ROOT, 'public/assets/js/app-layout.js');
const MASTER_INDEX = path.join(ROOT, 'public/assets/css/master-index.css');
const MODEL = path.join(ROOT, 'app/Models/Shipment.php');

const out = [];
const check = (name, ok, detail = '') => out.push([name, !!ok, detail]);

const view = fs.readFileSync(VIEW, 'utf8');
const documentsView = fs.readFileSync(DOCUMENTS_VIEW, 'utf8');
const css = fs.readFileSync(CSS, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const js = fs.readFileSync(JS, 'utf8');
const listJs = fs.readFileSync(path.join(ROOT, 'public/assets/js/master-list.js'), 'utf8');
const cashflowJs = fs.readFileSync(path.join(ROOT, 'public/assets/js/cashflows.js'), 'utf8');
const layoutJs = fs.readFileSync(LAYOUT_JS, 'utf8');
const layoutCss = fs.readFileSync(MASTER_INDEX, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const listCss = fs.readFileSync(LIST_CSS, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const tableCss = fs.readFileSync(path.join(ROOT, 'resources/css/components/tables.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const cashView = fs.readFileSync(CASHFLOW_VIEW, 'utf8');
const cashCss = fs.readFileSync(CASHFLOW_CSS, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const model = fs.readFileSync(MODEL, 'utf8');
/* the ledger's own model and controller: the party rule and the three writers
   that apply it (declared here with the rest — a `const` read above its own line
   is a TDZ crash that takes the whole gate with it) */
const cashflowsModel = fs.readFileSync(path.join(ROOT, 'app/Models/CashflowEntry.php'), 'utf8');
const cashflowsController = fs.readFileSync(path.join(ROOT, 'app/Http/Controllers/CashflowController.php'), 'utf8');

/* ------------------------------------------------------- 1. markup hygiene */

check('the view carries no inline styles',
    !/style="/.test(view),
    [...view.matchAll(/style="[^"]*"/g)].map(m => m[0]).slice(0, 3).join(' | '));

const headers = [...view.matchAll(/<th[^>]*>[\s\S]*?<\/th>/g)].map(m => m[0]);
check('every column header is a scope="col" header cell',
    headers.length > 0 && headers.every(h => /scope="col"/.test(h)), `${headers.length} headers`);

const bodyColspan = [...view.matchAll(/<td colspan="(\d+)"/g)].map(m => parseInt(m[1], 10));
check('no cell spans more columns than the table has',
    bodyColspan.every(span => span <= headers.length),
    `spans ${bodyColspan.join(', ')} vs ${headers.length} columns`);

/* the money column */
/* the cell keeps the is-num class that lines the figures up; any further
   attribute — the stacked-card label, for one — is not the guard's business,
   so the pin reads the class and what follows it, not the exact tag text */
check('the charges column is marked as numeric',
    /<th scope="col" class="[^"]*\bis-num\b[^"]*">Charges<\/th>/.test(view)
    && /class="[^"]*\bship-money\b[^"]*\bis-num\b[^"]*"/.test(view)
    && /<td class="is-num"[^>]*>\s*<strong>\{\{ \\App\\Models\\Shipment::formatInr\(\$pageSpendInr\)/.test(view));
check('the totals row keeps the money in the charges column',
    /<td class="is-num"[^>]*>\s*<strong>[\s\S]{0,200}Filtered total/.test(view));

/* the record number is the link, the product is the second line */
const cell = /<a class="ship-cell"[\s\S]*?<\/a>/.exec(view);
check('the shipment number is the link and the identity name the second line',
    !!cell && /ship-cell-id/.test(cell[0]) && /shipment_number/.test(cell[0])
    && cell[0].indexOf('ship-cell-id') < cell[0].indexOf('ship-cell-name'));

/* clickable rows */
check('the row carries the record URL as a click target',
    /<tr class="ship-row[^"]*is-clickable"[\s\S]{0,120}data-href="\{\{ route\('shipments\.show'/.test(view));
check('the row click skips interactive elements and text selections',
    /closest\('a, button, input, select, textarea, label, form, \.master-dropdown'\)/.test(listJs)
    && /getSelection\(\)[\s\S]{0,40}length/.test(listJs)
    && /MasterList\.rowNavigation/.test(js));

/* one primary action for the page, in the header */
/* Modals have their own footer buttons; the rule is about the page chrome. */
const chrome = view.slice(0, view.indexOf('id="quickShipmentModal"'));
const header = /@section\('page-actions'\)([\s\S]*?)@endsection/.exec(chrome)?.[1] ?? '';
const toolbar = chrome.slice(chrome.indexOf('master-list-bar'));
check('the header carries the page primary action',
    (header.match(/master-btn-primary/g) || []).length === 1,
    `${(header.match(/master-btn-primary/g) || []).length} in the header`);
/* The empty state's CTA and the save-view form's Save button are excluded:
   the first is the same action as the header's, shown only when the list is
   empty, and the second lives in a form that is hidden until asked for. */
const toolbarOnly = toolbar
    .replace(/@empty[\s\S]*?@endforelse/, '')
    .replace(/<form[^>]*id="saveViewForm"[\s\S]*?<\/form>/, '');
check('the toolbar carries at most one primary action (the filter submit)',
    (toolbarOnly.match(/master-btn-primary/g) || []).length <= 1,
    `${(toolbarOnly.match(/master-btn-primary/g) || []).length} in the toolbar`);
check('the primary action is bound by attribute, not by a single id',
    /\[data-quick-shipment\]/.test(js) && (view.match(/data-quick-shipment/g) || []).length >= 2);

/* toolbar */
check('the list bar and filter row share one inset',
    /\.master-list \.master-list-bar \{[\s\S]{0,120}padding: 16px/.test(listCss));

/* The filter row sits below the list bar. Its top gap and side inset belong
   to the surface, so every list gets them — the archive included,
   which is the list that had nothing at all and let its controls touch the
   divider. A module that restates them is the one place a fourth list could
   fall back out of line. */
const rowInsetBody = (text) => {
    const at = text.indexOf('.master-list .master-filter-row,');
    if (at === -1) return '';
    const open = text.indexOf('{', at);
    const close = text.indexOf('}', open);
    return open === -1 || close === -1 ? '' : text.slice(open + 1, close);
};
check('the surface owns the filter row inset, and no module restates it',
    /padding:\s*14px 16px 16px/.test(rowInsetBody(listCss))
    && /\.master-list \.master-filter-row:first-child \{/.test(listCss)
    && !/\.(ship|cashflow)-index \.master-filter-row \{/.test(css)
    && !/\.cashflow-documents \.master-filter-row \{/.test(cashCss),
    rowInsetBody(listCss).replace(/\s+/g, ' ').trim());
/* read the rule body, not a window over the file: a fixed-width window can
   stop short of the declaration that matters and pass on the one before it */
const listRuleBody = (text, selector) => {
    const at = text.indexOf(selector);
    if (at === -1) return '';
    const open = text.indexOf('{', at);
    const close = text.indexOf('}', open);
    return open === -1 || close === -1 ? '' : text.slice(open + 1, close);
};
const searchBody = listRuleBody(listCss, '.master-list .master-filter-row .master-search {');

check('the surface owns the search room, and no module restates it',
    /flex:\s*2 1 260px/.test(searchBody) && /max-width:\s*none/.test(searchBody)
    && !/\.(ship|cashflow)-index \.master-filter-row \.master-search \{/.test(css)
    && !/\.cashflow-documents \.master-filter-row \.master-search \{/.test(cashCss),
    searchBody.replace(/\s+/g, ' ').trim());
check('Reset only renders when something is filtered',
    /\$filtersActive/.test(view) && /@if \(\$filtersActive\)\s*<a class="master-btn master-btn-soft"/.test(view));

/* accessibility of the controls */
const labelBlocks = [...view.matchAll(/<label\b[\s\S]*?<\/label>/g)].map(m => m[0]);
const controls = [...view.matchAll(/<(input|select|textarea)\b[\s\S]*?(?<!-)>/g)]
    .map(m => m[0])
    .filter(tag => !/type="hidden"|hidden>/.test(tag));
/* a control is labelled when it has an aria-label, a <label for> pointing at
   its id, or a wrapping <label> */
const unlabelled = controls.filter(tag => {
    const id = /id="([^"]+)"/.exec(tag)?.[1];
    const labelledFor = id && labelBlocks.some(block =>
        new RegExp(`<label[^>]*for="${id}"`).test(block));
    const wrapped = labelBlocks.some(block => block.includes(tag));

    return !/aria-label=/.test(tag) && !labelledFor && !wrapped;
});
check('every toolbar control has an aria-label', unlabelled.length === 0,
    unlabelled.map(t => t.slice(0, 60)).join(' | '));
check('the row action button names its record',
    /aria-label="Actions for \{\{ \$shipment->shipment_number \}\}"/.test(view)
    && /aria-haspopup="true" aria-expanded="false"/.test(view));
check('the menu reports its state and closes on Escape',
    /setAttribute\('aria-expanded'/.test(fs.readFileSync(path.join(ROOT, 'public/assets/js/app-layout.js'), 'utf8'))
    && /e\.key !== 'Escape'/.test(fs.readFileSync(path.join(ROOT, 'public/assets/js/app-layout.js'), 'utf8')));

/* empty state */
check('the empty state explains itself and offers a way out',
    /master-list-empty-title/.test(view) && /Clear filters/.test(view) && /data-quick-shipment/.test(view));

/* ------------------------------------------------------- 2. status colours */

const STATUSES = [...model.matchAll(/public const STATUS_(\w+) = '([^']+)'/g)].map(m => m[2]);
check('the model exposes its statuses', STATUSES.length >= 6, STATUSES.join(', '));

const slug = status => status.replace(/_/g, '-');
const missingTone = STATUSES.filter(status =>
    !new RegExp(`\\.ship-status\\.status-${slug(status)}\\s*\\{[^}]*--tone-bg`).test(css));
check('every status has a tint', missingTone.length === 0, missingTone.join(', '));

const missingDark = STATUSES.filter(status =>
    !new RegExp(`:root\\[data-theme="dark"\\] \\.ship-index \\.ship-status\\.status-${slug(status)}`).test(css));
check('every status has a dark-theme foreground', missingDark.length === 0, missingDark.join(', '));

check('status badges are tinted, not filled',
    /\.ship-index \.ship-status,[\s\S]{0,400}background: var\(--tone-bg\)/.test(css)
    && /background: var\(--tone-bg\)[\s\S]{0,200}color: var\(--tone-fg\)/.test(css));
check('status badges carry a colour dot as well as the label',
    /\.ship-index \.ship-status::before/.test(css));
check('the raw label palette is gone (no unmixed CSS colours)',
    !/\.label-\d \{[^}]*background:(red|green|yellow|pink|blue|orange)/.test(css));

const missingLabel = [0, 1, 2, 3, 4, 5].filter(n =>
    !new RegExp(`\\.label-${n} \\{[^}]*--tone-bg`).test(css)
    || !new RegExp(`:root\\[data-theme="dark"\\] \\.label-${n} \\{[^}]*--tone-fg`).test(css));
check('every shipment-label tone has a light and dark value', missingLabel.length === 0,
    missingLabel.map(n => `label-${n}`).join(', '));

const TYPES = [...model.matchAll(/public const TYPE_(\w+) = '([^']+)'/g)].map(m => m[2]);
const missingType = TYPES.filter(type =>
    !new RegExp(`\\.ship-type\\.type-${type}\\s*\\{[^}]*--tone-bg`).test(css)
    || !new RegExp(`:root\\[data-theme="dark"\\] \\.ship-index \\.ship-type\\.type-${type}`).test(css));
check('every shipment type has a light and dark tone', missingType.length === 0,
    missingType.join(', '));

/* ------------------------------------------------------------ 3. the rows */

/* One rhythm for every table in the ERP, declared once. The module sheets used
   to restate their own cell padding (12/14 here, 14/12 on the invoice list) and
   the density switch then overrode the lot — three statements of one fact, and
   the table you saw depended on a local preference. The contract owns it now. */
check('the shared contract owns the row rhythm, and the module sheet agrees',
    (tableCss.match(/padding: 14px 16px/g) || []).length === 2
    && !/\.ship-index \.master-table (?:th|td)[\s\S]{0,60}padding/.test(css)
    && !/\[data-density/.test(tableCss + listCss + css + cashCss));
check('the money cell uses tabular figures through .is-num',
    /\.master-table td\.is-num \{[\s\S]{0,80}font-variant-numeric: tabular-nums/.test(
        fs.readFileSync(path.join(ROOT, 'public/assets/css/master-detail.css'), 'utf8')));
check('the action column is right-aligned', /\.ship-index \.master-table td:last-child \{\s*\n?\s*text-align: right/.test(css));
check('the order caption is one short line with the full rule as a tooltip',
    /<p class="master-list-hint"\s*\n?\s*title="Open shipments first/.test(view)
    && /Open shipments first &middot; closed block below/.test(view)
    && !/Order: <strong>/.test(view));
check('the closed divider carries a count',
    /master-list-group-count/.test(view) && /\.master-list-group-count/.test(listCss));

/* dark theme: every new surface uses a token, none a light-only literal */
/* a raw colour is a fixed colour; a fallback inside var() is the token
   system's safety net and stays allowed */
const listSection = (listCss + css.slice(css.indexOf('4. Shipment List')))
    .replace(/var\(\s*--[\w-]+\s*,[^()]*\)/g, 'var(--token)');
const lightLiterals = [...listSection.matchAll(/#[0-9a-f]{3,8}\b/gi)]
    .map(m => m[0])
    .filter(hex => !/^#fff$/i.test(hex));
check('the list rules use theme tokens rather than fixed colours',
    lightLiterals.length === 0, lightLiterals.join(', '));

/* --------------------------------------------- 4. the working surface */

/* applied filters — a filter nobody can see is a filter nobody can undo */
const appliedChips = [...view.matchAll(/\$chipUrl\('(\w+)'\)/g)].map(m => m[1]);
check('every filter the page can hold is shown as an applied chip',
    ['search', 'status', 'type', 'currency', 'from_date', 'to_date', 'attention'].every(key => appliedChips.includes(key)),
    appliedChips.join(', '));
const shipmentDrawerStart = view.indexOf('<x-drawer id="shipmentFiltersDrawer"');
const shipmentDrawerEnd = view.indexOf('</x-drawer>', shipmentDrawerStart);
const shipmentFilterDrawer = shipmentDrawerStart >= 0 && shipmentDrawerEnd > shipmentDrawerStart
    ? view.slice(shipmentDrawerStart, shipmentDrawerEnd)
    : '';
check('shipment type and both pickup-date bounds stay in the drawer',
    ['type', 'from_date', 'to_date'].every(name => shipmentFilterDrawer.includes('name="' + name + '"'))
    && ['type', 'from_date', 'to_date'].every(name => appliedChips.includes(name)));
check('an applied chip drops only its own filter and resets pagination',
    /request\(\)->except\(\[\$key, 'page'\]\)/.test(view));
check('the applied strip carries a clear-all escape',
    /class="master-list-applied-clear"/.test(view) && /Clear all filters/.test(view));
check('the applied strip is themed rather than light-only',
    /\.master-list \.master-list-applied-chip \{[\s\S]{0,400}var\(--mc-card-soft\)/.test(listCss)
    && /\.master-list-applied-x:hover \{[\s\S]{0,80}var\(--danger-light\)/.test(listCss));

/* Row density and column visibility were the reader's, kept on the device.
   Both are gone: one comfortable rhythm for every table, and the columns the
   controller sends. A local preference made two people look at two different
   tables — the office could not reproduce the screen it was asked about — and
   a hidden column took the figure the reader came for without saying so. */
const listViews = [];
(function walk(dir) {
    for (const entry of fs.readdirSync(path.join(ROOT, dir), { withFileTypes: true })) {
        const rel = path.join(dir, entry.name);
        if (entry.isDirectory()) walk(rel);
        else if (rel.endsWith('.blade.php')) listViews.push([rel, fs.readFileSync(path.join(ROOT, rel), 'utf8')]);
    }
})('resources/views');
const switchHooks = listViews
    .filter(([, source]) => /master-list-density|data-density|data-table-settings|data-table-key|data-table-density/.test(source))
    .map(([file]) => file);

check('no screen offers a density or a column switch',
    switchHooks.length === 0, switchHooks.join(', '));
check('no module script binds one either',
    !/MasterList\.density/.test(js + cashflowJs + listJs));

/* The toolkit is behaviour: navigation and the pinned-header shadow.
   Geometry is the sheet's, so the exports say exactly that. */
const listExports = (listJs.match(/return \{[\s\S]*?\};/) || [''])[0];
check('the toolkit carries behaviour, not table geometry',
    /rowNavigation: rowNavigation/.test(listExports)
    && /gridShadow: gridShadow/.test(listExports)
    && (listExports.match(/:\s*[a-zA-Z]+/g) || []).length === 2
    && !/createColumnChooser|createDensityControl|tableSettings|DENSITIES/.test(listJs));

/* the desktop grid — header and totals stay with the reader */
check('the desktop list scrolls with a pinned header and pinned totals',
    /@media \(min-width: 1200px\) \{[\s\S]{0,260}\.master-list \.master-table-wrap \{[\s\S]{0,120}max-height: calc\(100vh - 320px\)/.test(listCss)
    && /\.master-list \.master-table thead th \{[\s\S]{0,160}position: sticky;\s*\n?\s*top: 0/.test(listCss)
    /* Totals live immediately outside the bounded table scroller, so they stay
       visible without relying on sticky table-footer behaviour. */
    && /\.master-list \.master-list-foot \{[\s\S]{0,160}margin-top: 0;[\s\S]{0,120}border-top: 2px solid/.test(listCss));
check('the sticky header keeps its hairline (borders separated, not collapsed)',
    /@media \(min-width: 1200px\)[\s\S]{0,600}border-collapse: separate/.test(listCss));
check('the header lifts off the rows once the list is scrolled',
    /addEventListener\('scroll', sync, \{ passive: true \}\)/.test(listJs)
    && /\.is-scrolled thead th/.test(listCss));

/* the stacked mobile card: the same row, still labelled — and each label has
   to name a column the header really has. A label the head does not carry
   prints the card with a field the table above it never showed; a head with no
   label leaves its cell anonymous on a phone. Both lists and the archive are
   read, so the three views cannot drift apart. */
const labelContract = (file) => {
    /* Blade comments are stripped first: they are invisible to the browser but
       not to a regex, and the divider's comment literally says "<td>" */
    const text = fs.readFileSync(file, 'utf8').replace(/\{\{--[\s\S]*?--\}\}/g, '');
    const heads = [...text.matchAll(/<th scope="col"[^>]*>([\s\S]*?)<\/th>/g)]
        .map(m => m[1].replace(/<[^>]*>/g, '').replace(/&middot;|&nbsp;/g, ' ').trim());

    /* only the tables: a modal's markup has no cells, and a cell that spans
       columns is a divider or a total, not a column of its own */
    const cells = [];
    [...text.matchAll(/<table\b[\s\S]*?<\/table>/g)].forEach(table => {
        [...table[0].matchAll(/<td\b([^>]*)>/g)].forEach(cell => {
            if (/\bcolspan\b/i.test(cell[1])) return;
            cells.push(((cell[1].match(/data-label="([^"]+)"/) || [, ''])[1]).trim());
        });
    });

    return {
        file: path.relative(ROOT, file),
        heads,
        unlabelled: cells.filter(label => !label).length,
        off: cells.filter(label => label && !heads.includes(label))
    };
};
const labelledViews = [VIEW, CASHFLOW_VIEW, DOCUMENTS_VIEW].map(labelContract);
check('every card label names a column the header really has',
    labelledViews.every(v => v.heads.length >= 6 && v.off.length === 0 && v.unlabelled === 0),
    labelledViews.map(v => `${v.file}: ${v.heads.length} heads, ${v.unlabelled} unlabelled, off-head [${v.off.join(', ') || '—'}]`).join(' | '));
/* the one placeholder rule left in the file belongs to the *form* page's items
   table, so this looks for the list-page signature specifically */
check('the mobile card no longer relies on empty ::before placeholders',
    /attr\(data-label\)/.test(listCss)
    && !/\.master-table td:nth-child\(\d\)::before\{content:"";\}/.test(listCss));
check('the mobile card shadow is a theme token, not a fixed black',
    !/box-shadow:0 4px 18px rgba\(0,0,0,\.06\)/.test(listCss));

/* one rhythm: every first line on the same baseline, every second line too */
const lineUsers = (() => {
    const at = css.indexOf('min-height: var(--ship-line)');
    if (at < 0) return 0;
    const brace = css.lastIndexOf('{', at);
    if (brace < 0) return 0;
    const selectors = css.slice(Math.max(css.lastIndexOf('}', brace), 0) + 1, brace);
    return selectors.split(',').filter(sel => sel.trim()).length;
})();
check('every first line in a row shares one line box',
    /--ship-line: 20px/.test(css) && lineUsers >= 6, `${lineUsers} cells`);
check('every second line shares its own line box',
    /--ship-sub: 16px/.test(css) && /\.ship-index td \.master-sub \{[\s\S]{0,80}line-height: var\(--ship-sub\)/.test(css));

/* the closed divider is a row that spans the table: it must stay a table cell
   or the browser confines it to the first column */
/* read the real bodies: a fixed-width window over the file would reach into the
   next rule and "find" the flex that legitimately sits in .ship-group-inner */
const dividerCellBodies = [];
for (let at = listCss.indexOf('.master-list .master-list-group td {');
     at > -1;
     at = listCss.indexOf('.master-list .master-list-group td {', at + 1)) {
    dividerCellBodies.push(listCss.slice(at, listCss.indexOf('}', at)));
}
check('the closed divider spans the whole row',
    /<td colspan="8">[\s\S]{0,500}master-list-group-inner/.test(view)
    && /\.master-list \.master-list-group-inner \{[\s\S]{0,120}display: flex/.test(listCss)
    && dividerCellBodies.length > 0
    && dividerCellBodies.every(body => !/display\s*:\s*(inline-)?(flex|grid)/.test(body)),
    `${dividerCellBodies.length} rule(s)`);
check('the closed divider keeps its count at the far edge',
    /\.master-list \.master-list-group-inner \{[\s\S]{0,160}justify-content: space-between/.test(listCss));
check('the divider stays a hairline band, not a tinted block',
    /\.master-list \.master-list-group td \{[\s\S]{0,400}background: var\(--mc-card\)/.test(listCss));

/* The row menu is placed against the viewport: a panel inside a table cell is
   painted in its row's pass and clipped by the scroll box, so the placement
   has to measure the button and cap the panel, and it has to follow the page
   while it scrolls — or the panel detaches from the button it belongs to. */
check('the panel is measured and placed against the viewport, not the row',
    /getBoundingClientRect\(\)/.test(layoutJs)
    && /menu\.style\.left = left \+ 'px'/.test(layoutJs)
    && /menu\.style\.top = \(button\.bottom \+ MENU_GAP\)/.test(layoutJs));
check('the panel flips above the button when there is more room there',
    /const up = height > below && above > below/.test(layoutJs)
    && /menu\.style\.bottom = \(viewport - button\.top \+ MENU_GAP\)/.test(layoutJs));
check('the panel is capped to the room it actually has',
    /menu\.style\.maxHeight = room \+ 'px'/.test(layoutJs)
    && /Math\.max\(MENU_MIN, up \? above : below\)/.test(layoutJs));
check('an open panel follows the page while it scrolls',
    /document\.addEventListener\('scroll', placeOpenMenus, true\)/.test(layoutJs)
    && /window\.addEventListener\('resize', placeOpenMenus\)/.test(layoutJs));

/* the panel is portaled to <body> while it is open: inside the table it is
   painted in its row's pass, clipped by the scroll box, and trapped by any
   ancestor that creates a stacking context (a sticky cell, an opacity group),
   whatever z-index it asks for */
check('the open panel is moved out of the table and into the body',
    /document\.body\.appendChild\(menu\)/.test(layoutJs)
    && /menuHomes\.set\(menu, \{ parent: menu\.parentNode, next: menu\.nextSibling \}\)/.test(layoutJs));
check('it goes back where it came from when it closes',
    /home\.parent\.insertBefore\(menu, home\.next\)/.test(layoutJs)
    && /restoreMenu\(menu\)/.test(layoutJs));
check('a portaled panel is shown and hidden explicitly',
    /menu\.style\.display = 'block';/.test(layoutJs)
    && /menu\.style\.display = '';/.test(layoutJs));
check('the panel is remembered per dropdown, not found again after portaling',
    /const dropdownMenus = new WeakMap\(\)/.test(layoutJs)
    && /dropdownMenus\.set\(dropdown, menu\)/.test(layoutJs)
    && /const menuOf = \(dropdown\) => dropdownMenus\.get\(dropdown\)/.test(layoutJs));
check('a click on the panel belongs to the panel, not to the row under it',
    /closest\('a, button, input, select, textarea, label, form, \.master-dropdown'\)/.test(listJs));
check('the menu is only declared once, in master-index.css',
    /^\s*\.master-dropdown-menu\s*\{/m.test(layoutCss)
    && !/\.master-dropdown-menu/.test(
        fs.readFileSync(path.join(ROOT, 'public/assets/css/master-show.css'), 'utf8')
            .replace(/\/\*[\s\S]*?\*\//g, '')));

/* a closed row is muted in colour: opacity would stack the cell and swallow
   the row's own menu */
check('the closed rows are muted in colour, not in alpha',
    !/\.ship-index \.ship-row-closed td \{[\s\S]{0,300}opacity/.test(css)
    && /\.ship-index \.ship-row-closed td \{[\s\S]{0,300}color: var\(--mc-text-2\)/.test(css));

/* ------------------------------------------- 5. one list standard */

/* The cashflow list is the same surface as the shipment list: the same chrome
   classes, the same behaviour from the shared toolkit, and the same
   guarantees. A fix to one is a fix to both — and a change that only lands in
   one of them fails here. */
const CHROME = [
    ['root opts in', /\bmaster-list\b/],
    ['applied strip', /class="master-list-applied"/],
    ['applied chips', /class="master-list-applied-chip"/],
    ['clear-all escape', /class="master-list-applied-clear"/],
    ['table bar + order hint', /class="master-list-toolbar"[\s\S]{0,600}class="master-list-hint"/],
    ['group divider', /class="master-list-group"/],
    ['group count', /class="master-list-group-count"/],
    ['totals row', /class="master-list-total"/],
    ['empty state', /class="master-list-empty-title"/],
    ['empty-state actions', /class="master-list-empty-actions"/],
];

const missingChrome = [];
for (const [label, rx] of CHROME) {
    if (!rx.test(cashView)) missingChrome.push('cashflow: ' + label);
    if (!rx.test(view)) missingChrome.push('shipment: ' + label);
}
check('both list screens carry the same chrome', missingChrome.length === 0,
    missingChrome.join(' | '));
check('quick-filter chips are absent from the list headers',
    !/class="master-list-chips"/.test(view + cashView)
    && !/class="master-list-chip /.test(view + cashView));

/* every chrome class a view uses must exist in the shared sheet, so a list can
   never render an unstyled block */
const definedChrome = new Set([...listCss.matchAll(/\.(master-list[a-z-]*)/g)].map(m => m[1]));
const usedChrome = new Set(
    [...view.matchAll(/master-list[a-z-]+/g), ...cashView.matchAll(/master-list[a-z-]+/g)].map(m => m[0])
);
const undefinedChrome = [...usedChrome].filter(name => !definedChrome.has(name)).sort();
check('every chrome class the lists use is defined in the shared sheet',
    undefinedChrome.length === 0, undefinedChrome.join(', '));

/* one owner: the module sheets keep their own cells, not a second copy of the
   chrome */
check('no module sheet re-declares the list chrome',
    !/\.master-list(?:-(?:bar|saved|save-view|applied|toolbar|hint|group|total|empty|chips|chip))?(?![a-z-])/.test(css)
    && !/\.master-list(?:-(?:bar|saved|save-view|applied|toolbar|hint|group|total|empty|chips|chip))?(?![a-z-])/.test(cashCss));

/* the same behaviour, from one toolkit */
const toolkitCalls = ['rowNavigation', 'gridShadow']
    .filter(name => js.includes('MasterList.' + name) && cashflowJs.includes('MasterList.' + name));
check('both lists drive the shared list toolkit',
    toolkitCalls.length === 2, 'missing in one list: ' + toolkitCalls.join(', '));

/* the list is the module's front door: the pages it links to and the dialogs
   it opens must stay reachable from it (a rebuild once shipped a list that
   rendered two modals nobody could open) */
const moduleRoutes = ['cashflows.create', 'cashflows.reports', 'settings.cashflow'];
const missingRoutes = moduleRoutes.filter(name => !cashView.includes("route('" + name + "'"));
check("the cashflow list keeps the module's destinations", missingRoutes.length === 0,
    missingRoutes.join(', '));

const cashModals = [...cashView.matchAll(/id="((?!open)\w*Modal)"/g)].map(m => m[1]);
const orphanModals = cashModals.filter(id =>
    !cashView.includes('id="open' + id[0].toUpperCase() + id.slice(1) + '"'));
check("every dialog the cashflow list renders has a way to open it",
    cashModals.length >= 2 && orphanModals.length === 0, orphanModals.join(', '));

/* the mobile card contract: every cell keeps the column name it had */
const cashLabels = [...cashView.matchAll(/data-label="([^"]+)"/g)].map(m => m[1]);
check('the cashflow list keeps its column names on mobile too',
    cashLabels.length >= 6, cashLabels.join(', '));

/* the ledger's own cells: money lines up, and credit and debit are told apart
   by colour that exists in both themes */
check('the ledger columns line up like the shipment list',
    /class="is-num">Credit</.test(cashView)
    && /class="is-num">Debit</.test(cashView)
    && /class="is-num">Balance</.test(cashView)
    && (cashView.match(/class="cf-money is-num/g) || []).length === 3
    && /class="[^"]*\bship-money\b[^"]*\bis-num\b[^"]*"/.test(view));

const cashStatuses = [...fs.readFileSync(path.join(ROOT, 'app/Models/CashflowEntry.php'), 'utf8')
    .matchAll(/function accountingStatusOptions\(\): array[\s\S]*?return \[([\s\S]*?)\];/g)]
    .flatMap(m => [...m[1].matchAll(/'(\w+)' =>/g)].map(x => x[1]));

/* plain string lookup: no escapes to get wrong, and the sheet is ours */
const statusTone = (status, prefix) => {
    const at = cashCss.indexOf(prefix + '.cashflow-index .cf-status.status-' + status + ' {');
    return at === -1 ? '' : cashCss.slice(at, at + 160);
};

const missingCashStatus = cashStatuses.filter(status =>
    !statusTone(status, '').includes('--tone-bg')
    || !statusTone(status, ':root[data-theme="dark"] ').includes('--tone-fg'));

check('every settlement status has a light and a dark tone',
    cashStatuses.length >= 2 && missingCashStatus.length === 0,
    cashStatuses.join(', ') + (missingCashStatus.length ? ' — missing ' + missingCashStatus.join(', ') : ''));

/* and the same for the money colours: a tint that only works on white is a
   light-theme-only fix */
check('credit and debit keep their colour on the dark panel',
    /\.cashflow-index \.cf-credit/.test(cashCss)
    && cashCss.includes(':root[data-theme="dark"] .cashflow-index .cf-credit')
    && cashCss.includes(':root[data-theme="dark"] .cashflow-index .cf-debit'));

/* chrome that only makes sense at one width must stay inside that breakpoint:
   a mobile card label that leaks onto the desktop table is exactly the kind of
   change that used to pass review and break the list */
const mediaBlocks = (cssText, query) => {
    const blocks = [];
    let from = 0;
    for (;;) {
        const at = cssText.indexOf('@media (' + query + ')', from);
        if (at === -1) return blocks;
        const open = cssText.indexOf('{', at);
        let depth = 0;
        for (let i = open; i < cssText.length; i++) {
            if (cssText[i] === '{') depth++;
            else if (cssText[i] === '}') {
                depth--;
                if (depth === 0) {
                    blocks.push(cssText.slice(open, i));
                    from = i;
                    break;
                }
            }
        }
        if (from === 0) return blocks;
    }
};

/* the needle must live inside a block for that width, and nowhere else */
const onlyInMedia = (cssText, query, needle) => {
    const blocks = mediaBlocks(cssText, query);
    let rest = cssText;
    blocks.forEach(b => { rest = rest.split(b).join(''); });
    return blocks.some(b => b.includes(needle)) && !rest.includes(needle);
};

check('the mobile card labels only exist below the card breakpoint',
    onlyInMedia(listCss, 'max-width: 767px', 'td[data-label]::before'));

check('no sheet carries a second row rhythm',
    !/\[data-density/.test(listCss + tableCss + css + cashCss));

/* ---- table shell integrity ----
   A table lays out as one box: the header and the body share a column grid
   only while the <table> keeps its own display. Rewriting that display to
   block/flex/grid makes the browser wrap thead and tbody in two anonymous
   tables, the two stop sharing a grid, and every cell lands in the wrong
   column — the misplaced-card render. Only the phone band may restack the
   shell; above it the table stays a table and its wrapper does the scrolling. */

const CSS_DIR = path.join(ROOT, 'public/assets/css');
const readSheet = file => fs.readFileSync(path.join(CSS_DIR, file), 'utf8')
    .replace(/\/\*[\s\S]*?\*\//g, '');

const cssRules = (text, query = '') => {
    const rules = [];
    let i = 0;
    while (i < text.length) {
        const at = text.indexOf('@media', i);
        const brace = text.indexOf('{', i);
        if (at !== -1 && (brace === -1 || at < brace)) {
            const open = text.indexOf('{', at);
            let depth = 0, end = open;
            for (; end < text.length; end++) {
                if (text[end] === '{') depth++;
                else if (text[end] === '}') {
                    depth--;
                    if (depth === 0) break;
                }
            }
            rules.push(...cssRules(text.slice(open + 1, end), text.slice(at + 6, open).trim()));
            i = end + 1;
            continue;
        }
        if (brace === -1) break;
        const close = text.indexOf('}', brace);
        if (close === -1) break;
        rules.push({ query, sel: text.slice(i, brace).trim(), body: text.slice(brace + 1, close) });
        i = close + 1;
    }
    return rules;
};

/* the shell nodes: the table itself and the boxes the browser lays out inside
   it. A <span> inside a cell is the module's business, not the shell's — only
   the compound a rule ends on decides which box gets the display. */
const shellSelector = sel => sel.split(',').some(part => {
    const p = part.trim().replace(/::?[\w-]+(\([^)]*\))?/g, '').trim();
    if (!p) return false;
    const last = p.split(/[\s>+~]+/).pop();
    return /\.master-table(\.[\w-]+)*$/.test(last) || /^(table|tbody|thead|tfoot|tr|td|th)$/i.test(last);
});

/* exactly one restack is legitimate: the labelled-card layout, below the phone
   breakpoint, owned by the shared sheet and scoped to the list surface */
const restacked = sheet => cssRules(readSheet(sheet))
    .filter(r => shellSelector(r.sel)
        && /(^|;)\s*display\s*:\s*(block|flex|grid|inline-block|inline-flex|inline)\b/i.test(r.body))
    .map(r => {
        const max = /max-width:\s*(\d+)px/.exec(r.query);
        return {
            query: r.query || 'top level',
            sel: r.sel,
            phone: !!(max && parseInt(max[1], 10) <= 768),
            list: /\.master-table\b/.test(r.sel)
        };
    });

const CSS_SHEETS = fs.readdirSync(CSS_DIR).filter(f => f.endsWith('.css'));
const wideRestacks = CSS_SHEETS
    .flatMap(f => restacked(f).filter(r => !r.phone).map(r => f + ' ' + r.query + ' { ' + r.sel + ' }'));

check('no sheet restacks the table shell outside the phone band',
    wideRestacks.length === 0, wideRestacks.join(' | '));

const moduleRestacks = restacked('shipments.css').filter(r => r.list).map(r => r.query + ' { ' + r.sel + ' }');

check('the module sheet leaves the list shell alone; the shared sheet owns it',
    moduleRestacks.length === 0
    && onlyInMedia(listCss, 'max-width: 767px', '.master-list .master-table tbody'),
    moduleRestacks.join(' | '));

/* the shell is pinned node by node: table, then the boxes inside it. Each pin
   is a full declaration, so `display: table-header-group` cannot answer for
   `display: table`. */
const SHELL_PINS = ['display: table;', 'display: table-header-group;', 'display: table-row-group;',
    'display: table-row;', 'display: table-cell;'];

check('the shared sheet pins the shell above the phone band',
    SHELL_PINS.every(pin => onlyInMedia(listCss, 'min-width: 768px', pin)));

/* a table wider than its card scrolls in its wrapper; a table without one has
   nowhere to scroll, so the shell is part of the markup contract too */
const bladeFiles = [];
const walkViews = dir => fs.readdirSync(dir, { withFileTypes: true }).forEach(entry => {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) walkViews(full);
    else if (entry.name.endsWith('.blade.php')) bladeFiles.push(full);
});
walkViews(path.join(ROOT, 'resources/views'));

const bareTables = [];
bladeFiles.forEach(file => {
    const text = fs.readFileSync(file, 'utf8');
    let from = 0;
    for (;;) {
        const at = text.indexOf('<table class="master-table', from);
        if (at === -1) break;
        const wrapAt = Math.max(
            text.lastIndexOf('master-table-wrap', at),
            text.lastIndexOf('master-list-foot', at)
        );
        if (wrapAt === -1 || wrapAt < text.lastIndexOf('</table>', at)) {
            bareTables.push(path.relative(ROOT, file) + ' line ' + (text.slice(0, at).split('\n').length));
        }
        from = at + 1;
    }
});

check('every table in a view sits in a .master-table-wrap',
    bareTables.length === 0, bareTables.join(', '));

/* ---- one owner for the chrome ----
   The list controls — bars, filters, applied strips, density and empty states —
   belong to the shared surface. Module compatibility sheets may normalize a
   table cell beneath the list root, but must not redraw those controls. The
   generated fallback duplicates its source and is excluded from this scan. */
const chromeSelector = /\.master-list-(?:bar|saved|save-view|applied|toolbar|hint|density|group|total|empty)\b/;
const chromeOwners = CSS_SHEETS
    .filter(f => !['master-list.css', 'design-system.css'].includes(f))
    .filter(f => chromeSelector.test(fs.readFileSync(path.join(CSS_DIR, f), 'utf8')
        .replace(/\/\*[\s\S]*?\*\//g, '')));
check('no sheet but the surface styles the list chrome',
    chromeOwners.length === 0, chromeOwners.join(', '));

/* A view that carries any of the list chrome must opt into the surface: the
   root class is what hands it the bar, applied strip and
   row insets. A view that carries the chrome without the root inherits none of
   it — which is exactly how the archive's controls ended up sitting on the
   divider. */
const carriesChrome = f =>
    /class="[^"]*\bmaster-list-|master-list-(bar|saved|applied|toolbar|table)\b/
        .test(fs.readFileSync(f, 'utf8'));
/* the root is the class on its own — not a chrome element that merely starts
   with the same name (master-list-bar is not the opt-in) */
const optsIn = f => /\bclass="[^"]*\bmaster-list(?![-\w])/.test(fs.readFileSync(f, 'utf8'));

/* A partial is not a page: it is drawn inside somebody else's root, so it has
   no root of its own to opt in with — the page that includes it must opt in,
   and it must be included by at least one page. */
const isFragment = f => /[\\/]partials[\\/]/.test(f);
const chromePages = bladeFiles.filter(f => !isFragment(f) && carriesChrome(f));
const offSurface = chromePages.filter(f => !optsIn(f));
check('every view that carries the list chrome opts into the surface',
    chromePages.length >= 3 && offSurface.length === 0,
    offSurface.map(f => path.relative(ROOT, f)).join(', ') || chromePages.length + ' views');

const chromeFragments = bladeFiles.filter(f => isFragment(f) && carriesChrome(f)).map(f => ({
    file: f,
    name: path.relative(path.join(ROOT, 'resources/views'), f).replace(/\.blade\.php$/, '').split(path.sep).join('.'),
}));
const borrowedFrom = chromeFragments.map(fragment => ({
    ...fragment,
    hosts: bladeFiles.filter(f => !isFragment(f) && fs.readFileSync(f, 'utf8').includes("@include('" + fragment.name + "'")),
}));
check('a fragment borrows the surface from the page that draws it',
    borrowedFrom.every(entry => entry.hosts.length > 0 && entry.hosts.every(optsIn)),
    borrowedFrom.filter(e => e.hosts.length === 0 || !e.hosts.every(optsIn))
        .map(e => e.name + ' -> ' + (e.hosts.map(h => path.relative(ROOT, h)).join(' ') || 'no page includes it'))
        .join(', '));

/* Quick-filter links are no longer a list-header control. Their dimensions
   remain available in the same GET drawer form, so applying one criterion does
   not discard the others. */
const listingBladeFiles = bladeFiles.filter(file => !isFragment(file));
const quickFilterViews = listingBladeFiles.filter(file => {
    const text = fs.readFileSync(file, 'utf8');
    return /class="[^"]*\bmaster-list-chips\b/.test(text)
        || /class="[^"]*\bmaster-list-chip(?:\s|\")/.test(text);
});
check('listing views have no quick-filter chip rows', quickFilterViews.length === 0,
    quickFilterViews.map(file => path.relative(ROOT, file)).join(', '));

/* Stock's register and count history are lists too: their remaining GET
   criteria belong in the shared drawer, and each applied value needs its own
   removal URL. Keep the browser workflow wired to the same contract. */
const stockIndexView = fs.readFileSync(path.join(ROOT, 'resources/views/stock/index.blade.php'), 'utf8');
const stockCountsView = fs.readFileSync(path.join(ROOT, 'resources/views/stock/counts/index.blade.php'), 'utf8');
const stockCss = fs.readFileSync(path.join(ROOT, 'public/assets/css/stock.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const stockBrowser = fs.readFileSync(path.join(ROOT, 'tools/checks/stock-reconciliation-browser.cjs'), 'utf8');
const drawerContent = (source, id) => {
    const start = source.indexOf(`<x-drawer id="${id}"`);
    const end = source.indexOf('</x-drawer>', start);
    return start >= 0 && end > start ? source.slice(start, end) : '';
};
const stockDrawer = drawerContent(stockIndexView, 'stockFiltersDrawer');
const stockCountsDrawer = drawerContent(stockCountsView, 'stockCountFiltersDrawer');
const listFilterActions = fs.readFileSync(path.join(ROOT, 'resources/views/components/list-filter-actions.blade.php'), 'utf8');
check('stock register search stays visible while archive and balance filters use a shared drawer',
    /<x-list-filter-actions[\s\S]*form-id="stockFiltersForm"[\s\S]*drawer="stockFiltersDrawer"[\s\S]*search-name="search"/.test(stockIndexView)
    && /<form id="stockFiltersForm" method="GET"/.test(stockIndexView)
    && /name="\{\{ \$searchName \}\}"[\s\S]*form="\{\{ \$formId \}\}"/.test(listFilterActions)
    && ['status', 'filter'].every(name => stockDrawer.includes(`name="${name}"`))
    && !/class="master-list-chips"/.test(stockIndexView));
check('stock register applied filters each remove their own key and retain siblings',
    ['search', 'status', 'filter'].every(key => stockIndexView.includes(`$filterUrl('${key}')`))
    && /collect\(request\(\)->query\(\)\)->except\(\[\$key, 'page'\]\)/.test(stockIndexView)
    && /\$name === 'filter' && \$value === 'all'/.test(stockIndexView)
    && /\$name === 'status' && \$value === 'active'/.test(stockIndexView)
    && /class="master-list-applied-clear"/.test(stockIndexView));
check('physical-count status lives in a shared drawer with removable applied state',
    /<x-list-filter-actions[\s\S]*form-id="stockCountFiltersForm"[\s\S]*drawer="stockCountFiltersDrawer"/.test(stockCountsView)
    && /<form id="stockCountFiltersForm" method="GET"/.test(stockCountsView)
    && stockCountsDrawer.includes('name="status"')
    && /\$filterUrl\(\)/.test(stockCountsView)
    && /collect\(request\(\)->query\(\)\)->except\(\['status', 'page'\]\)/.test(stockCountsView)
    && !/class="master-list-chips"/.test(stockCountsView));
check('both stock filter drawers use a supported shared-drawer size',
    /size="medium"/.test(stockDrawer) && /size="medium"/.test(stockCountsDrawer)
    && !/size="small"/.test(stockIndexView + stockCountsView));
check('stock list styles no longer impose the old standalone filter grid',
    /\.stock-filter\s*\{\s*display:\s*block;/.test(stockCss)
    && !/\.stock-filter\s*\{[^}]*display:\s*grid/.test(stockCss));
check('the stock browser workflow opens both filter drawers and checks sibling preservation',
    /async function testListFilters\(page\)/.test(stockBrowser)
    && /await testListFilters\(page\)/.test(stockBrowser)
    && /stockFiltersDrawer/.test(stockBrowser)
    && /stockCountFiltersDrawer/.test(stockBrowser)
    && /query\.get\('filter'\)/.test(stockBrowser));

const cashDrawerStart = cashView.indexOf('<x-drawer id="cashflowFiltersDrawer"');
const cashDrawerEnd = cashView.indexOf('</x-drawer>', cashDrawerStart);
const cashDrawer = cashDrawerStart >= 0 && cashDrawerEnd > cashDrawerStart
    ? cashView.slice(cashDrawerStart, cashDrawerEnd)
    : '';
const documentDrawerStart = documentsView.indexOf('<x-drawer id="cashflowDocumentFiltersDrawer"');
const documentDrawerEnd = documentsView.indexOf('</x-drawer>', documentDrawerStart);
const documentDrawer = documentDrawerStart >= 0 && documentDrawerEnd > documentDrawerStart
    ? documentsView.slice(documentDrawerStart, documentDrawerEnd)
    : '';
check('cashflow direction, document state and dates remain in the drawer forms',
    ['transaction_type', 'documents', 'accounting_status', 'date_from', 'date_to'].every(name => cashDrawer.includes(`name="${name}"`))
    && ['state', 'party', 'date_from', 'date_to'].every(name => documentDrawer.includes(`name="${name}"`))
    && /@selected\(\$transactionType === 'debit'\)/.test(cashDrawer)
    && /@selected\(\$documents === 'missing'\)/.test(cashDrawer)
    && /@selected\(\(\$state \?\? 'all'\) === 'unlinked'\)/.test(documentDrawer));

/* The shared date vocabulary still names applied date ranges and handles
   periods throughout the application; the ledger no longer presents them as
   quick-view links or performs count-per-chip queries. */
const rangeHelper = fs.readFileSync(path.join(ROOT, 'app/Helpers/DateRanges.php'), 'utf8');
const cashController = fs.readFileSync(path.join(ROOT, 'app/Http/Controllers/CashflowController.php'), 'utf8');
const rangeLabels = /public const LABELS = \[([\s\S]*?)\];/.exec(rangeHelper);
check('the shared date-range keys and labels remain available',
    !!rangeLabels
    && ['this_month', 'last_month', 'this_year', 'last_year']
        .every(key => rangeLabels[1].includes(`'${key}'`))
    && /public static function presets\(/.test(rangeHelper)
    && /public static function keyOf\(/.test(rangeHelper)
    && /DateRanges::keyOf\(/.test(cashController));
check('applied date ranges remain named and removable as one date pair',
    /\$activeRange \? 'Period' : 'Dates'/.test(cashView)
    && /\$dateRangeLabels\[\$activeRange\]/.test(cashView)
    && /except\(\['date_from', 'date_to', 'page'\]\)/.test(cashView));
check('the ledger no longer computes count-per-chip queries',
    !/function chipCounts\(/.test(cashController)
    && !/chipCounts/.test(cashView)
    && !/DateRanges::presets\(/.test(cashController));

/* And nobody patches the shared chrome with an inline style: that is how a
   missing inset gets hidden — products/index carried an inline
   padding-top:22px on its filter row until the sheet owned the rule. */
const chromeInline = bladeFiles.filter(f =>
    /class="[^"]*\bmaster-(filter-row|list-)[^"]*"[^>]*style="[^"]*(padding|margin)/
        .test(fs.readFileSync(f, 'utf8')));
check('no view patches the shared chrome with an inline style',
    chromeInline.length === 0, chromeInline.map(f => path.relative(ROOT, f)).join(', '));

/* A filter row that opens a card carries its own top inset, or its controls
   touch the card's edge — and one that follows a toolbar must not gain a
   second gap. */
check('the sheet gives an opening filter row its top inset',
    /\.master-filter-row:first-child \{[\s\S]{0,120}padding-top: 22px/.test(layoutCss)
    && /\.master-list \.master-filter-row:first-child \{/.test(listCss));

/* ---- same opening strip ----
   Both lists open with five flat tiles in the same shape: a title and a value,
   and only the last one carries a second line. A tile that grows a sub-line is
   a visible difference between two screens that are meant to be one design. */
const statsBlock = text => {
    const from = text.indexOf('<div class="master-stats');
    const to = text.indexOf('<div class="master-card', from);
    return from === -1 || to === -1 ? '' : text.slice(from, to);
};

const shipStats = statsBlock(view);
const cashStats = statsBlock(cashView);
check('both lists open with the same strip of tiles',
    (shipStats.match(/master-stat--flat/g) || []).length === 5
    && (cashStats.match(/master-stat--flat/g) || []).length === 5
    && (shipStats.match(/class="master-sub"/g) || []).length === 1
    && (cashStats.match(/class="master-sub"/g) || []).length === 1,
    'shipments ' + (shipStats.match(/master-stat--flat/g) || []).length
    + ' tiles / ' + (shipStats.match(/class="master-sub"/g) || []).length + ' with a sub-line'
    + ', cashflow ' + (cashStats.match(/master-stat--flat/g) || []).length
    + ' / ' + (cashStats.match(/class="master-sub"/g) || []).length);

/* ---- the ledger keeps every door open ----
   Both ways to record an entry, and the account an entry lands in, stay one
   click from the list: the quick dialog, the detailed form, and the add-account
   button sitting with its account selector inside the shared filter drawer. */
const accountLabelAt = cashView.indexOf('for="cashflowFilterAccount"');
const accountSelectAt = cashView.indexOf('name="account_id"', accountLabelAt);
const accountButtonAt = cashView.indexOf('id="openAccountModal"');
const statusLabelAt = cashView.indexOf('for="cashflowFilterAccountingStatus"');
const cashFooterAt = cashView.indexOf('<x-slot:footer>', accountButtonAt);
check('the ledger keeps every door open',
    cashView.includes("route('cashflows.create')")
    && cashView.includes("route('cashflows.quickStore')")
    && accountLabelAt > cashDrawerStart && accountSelectAt > accountLabelAt
    && accountButtonAt > accountSelectAt && statusLabelAt > accountButtonAt
    && /class="master-btn master-btn-ghost cf-account-add" id="openAccountModal"/.test(cashView)
    && accountButtonAt < cashFooterAt && cashFooterAt < cashDrawerEnd
    && /\.cashflow-index \.core-drawer-fields \.cf-account-add \{[^}]*align-self:\s*flex-start/.test(cashCss),
    'the account and status selectors share a grid row, with add-account directly below its selector');

/* ---- same composition, same order ----
   The two lists are the same screen with different data, so they render the
   same components in the same sequence. Blade comments are stripped and repeats
   collapse to first appearance.
*/
const composition = text => {
    const markup = text.replace(/\{\{--[\s\S]*?--\}\}/g, '');
    const seen = [];
    for (const name of markup.match(/master-list[a-z-]*/g) || []) {
        if (!seen.includes(name)) seen.push(name);
    }
    return seen;
};

const shipComposition = composition(view);
const cashComposition = composition(cashView);
const sharedComposition = [
    'master-list', 'master-list-applied', 'master-list-toolbar', 'master-list-group',
    'master-list-empty', 'master-list-total'
];
const followsOrder = (composition, required) => {
    let at = -1;
    return required.every(name => {
        at = composition.indexOf(name, at + 1);
        return at !== -1;
    });
};
check('the two lists share the same core composition in the same order',
    followsOrder(shipComposition, sharedComposition)
    && followsOrder(cashComposition, sharedComposition),
    'shipments and cashflow may add module actions, but the shared list shell keeps one reading order');

/* ---- same geometry ----
   A row on one list has to be the same height, with its second line starting at
   the same place, as a row on the other. Both module sheets carry the same
   measurements; this compares them instead of trusting a comment. */
const ruleBody = (text, selector) => {
    const at = text.indexOf(selector);
    if (at === -1) return '';
    const open = text.indexOf('{', at);
    const close = text.indexOf('}', open);
    return open === -1 || close === -1 ? '' : text.slice(open + 1, close);
};

const shipCell = ruleBody(css, '.ship-index .master-table th,');
const cashCell = ruleBody(cashCss, '.cashflow-index .master-table th,');
const cashHeader = ruleBody(cashCss, '.cashflow-index .master-table th {');
const cashLink = ruleBody(cashCss, '.cashflow-index .cf-entry-link {');

check('the cashflow row key is a blue hyperlink with a hand cursor',
    /<a class="cf-entry-link" href="\{\{ route\('cashflows\.show', \$entry\) \}\}">[\s\S]*?\$entry->particular/.test(cashView)
    && /color:\s*var\(--ui-accent\)/.test(cashLink)
    && /cursor:\s*pointer/.test(cashLink)
    && /\.cashflow-index \.cf-entry-link:hover,[\s\S]{0,100}focus-visible/.test(cashCss)
    && /text-decoration:\s*underline/.test(ruleBody(cashCss, '.cashflow-index .cf-entry-link:hover,')));
check('cashflow table headers use the strong theme text colour',
    /color:\s*var\(--mc-text\)/.test(cashHeader));
check('the removed switches leave no styling behind',
    !/master-list-density|core-table-density|core-column-chooser|core-table-toolbar/
        .test(listCss + tableCss));

check('both lists measure their table the same way',
    !/padding/.test(shipCell) && !/padding/.test(cashCell)
    && /padding: 14px 16px/.test(tableCss)
    && /margin-top:\s*4px/.test(ruleBody(css, '.ship-index td .master-sub {'))
    && /margin-top:\s*4px/.test(ruleBody(cashCss, '.cashflow-index td .master-sub {')));

const lineToken = sheet => /--\w+-line:\s*(\d+)px/.exec(sheet)?.[1];
const subToken = sheet => /--\w+-sub:\s*(\d+)px/.exec(sheet)?.[1];
/* The compact pass is gone with the switch, so the two sheets only have to
   agree on the one rhythm they both keep. */

check('both lists share one row rhythm',
    lineToken(css) === lineToken(cashCss) && lineToken(css) === '20'
    && subToken(css) === subToken(cashCss) && subToken(css) === '16'
    && /min-height:\s*var\(--\w+-line\)/.test(css) && /min-height:\s*var\(--\w+-line\)/.test(cashCss),
    'line ' + lineToken(css) + '/' + lineToken(cashCss) + ' sub ' + subToken(css) + '/' + subToken(cashCss));

/* Every table names a width per column, and the widths are 1..n with no gap:
   a column without one is the column that reflows. The count is read per root
   rather than per sheet, so a second table in the same module — the document
   archive — is measured on its own columns, not on its neighbour's. */
const columnHints = (sheet, root) => [
    ...sheet.matchAll(new RegExp('\\.' + root + ' \\.master-table th:nth-child\\((\\d+)\\) \\{ width:', 'g')),
].map(match => Number(match[1]));

const contiguous = columns => columns.length > 0
    && columns.every((column, index) => column === index + 1);

const headingCount = (source, root) => (source.match(/<th scope="col"/g) || []).length;

const shipColumns = columnHints(css, 'ship-index');
const ledgerColumns = columnHints(cashCss, 'cashflow-index');
const archiveColumns = columnHints(cashCss, 'cashflow-documents');
const alignsLast = sheet => /th:last-child,[\s\S]{0,60}td:last-child \{[\s\S]{0,40}text-align: right/.test(sheet);

check('every list table stops its columns from reflowing',
    shipColumns.length >= 7 && contiguous(shipColumns)
    && contiguous(ledgerColumns) && ledgerColumns.length === headingCount(cashView, 'cashflow-index')
    && contiguous(archiveColumns) && archiveColumns.length === headingCount(documentsView, 'cashflow-documents')
    && alignsLast(css) && alignsLast(cashCss),
    'ship ' + shipColumns.length + ' ledger ' + ledgerColumns.length + ' archive ' + archiveColumns.length
    + ' headings ' + headingCount(cashView) + '/' + headingCount(documentsView));

/* The chrome is loaded once, by the shell, after the module sheet a page pushes
   — so the chrome wins its own properties without out-specifying the module
   cells, and no page can forget it. The statement page wore .master-list and
   never loaded the sheet at all, which is how two of its cards ended up flush. */
const layoutView = fs.readFileSync(path.join(ROOT, 'resources/views/layouts/app.blade.php'), 'utf8');
check('the shared sheet loads after the module sheet, for every page',
    /assets\/css\/cashflows\.css/.test(cashView) && /assets\/css\/shipments\.css/.test(view)
    && layoutView.indexOf("@stack('styles')") !== -1
    && layoutView.indexOf("@stack('styles')") < layoutView.indexOf('assets/css/master-list.css')
    && (layoutView.match(/assets\/css\/master-list\.css/g) || []).length === 1
    && bladeFiles
        .filter(f => ! f.endsWith('layouts/app.blade.php'))
        .every(f => ! /assets\/css\/master-list\.css/.test(fs.readFileSync(f, 'utf8'))));

/* The list prints the date it was filtered by; it never parses it. A filter
   value that is not a day (a range name from a link) used to
   reach Carbon inside the template and take the page down with a 500. */
/* An empty search box is an empty search box: the ledger's own control must
   print the filter it was given (nothing), not the filter vocabulary's sentinel.
   The value the box shows is the same value that narrows the query, so a
   sentinel leaking into one leaks into the other. */
check('an empty topbar search shows nothing, and searches for nothing',
    /search-name="search"/.test(cashView)
    && /:search-value="\$search"/.test(cashView)
    && /name="\{\{ \$searchName \}\}"/.test(listFilterActions)
    && /value="\{\{ \$searchValue \}\}"/.test(listFilterActions)
    && /'searchValue' => ''/.test(listFilterActions)
    && ! /\$search \?: 'all'/.test(cashView));

check('a date filter is printed by the list, never parsed by it',
    ! /Carbon::parse\(/.test(cashView)
    && ! /Carbon::parse\(/.test(documentsView)
    && /DateRanges::display\(\$dateFrom, 'start'\)/.test(cashView)
    && /DateRanges::display\(\$dateTo, 'today'\)/.test(cashView)
    && /DateRanges::display\(\$dateFrom, 'start'\)/.test(documentsView));

/* Two blocks of one list page are two blocks: the shell owns the space between
   them (any count of cards, in any module), so no module has to space its own
   page — and a stats row fills its width whether the page shows three figures,
   four or five, instead of leaving an empty column at the end. */
/* The rule, not the selector that happens to end it: this used to assert that
   `.master-card + .master-card {` sat straight in front of the body, which is
   true only until another block joins the list — and then the guard fails on a
   sheet that just got more correct. Ask the rule for its body and its members. */
const rhythmRule = cssRules(listCss).find(rule =>
    rule.sel.split(',').some(sel => sel.trim() === '.master-list > .master-card + .master-card'));

check("the blocks of a page keep the page's own rhythm",
    !! rhythmRule
    && rhythmRule.query === 'screen'
    && /margin-top:\s*24px/.test(rhythmRule.body)
    /* every wrapper that stacks cards as blocks is named in that one rule */
    && ['.cf', '.ship', '.vendor-show', '.client-show', '.emp'].every(wrapper =>
        rhythmRule.sel.split(',').some(sel => sel.trim().startsWith(wrapper + ' > .master-card')))
    /* …and when the block under the card is the two-column grid — a grid owns the
       gutter between its columns and never the space above itself, so without
       this the account page's identity strip shared an edge with the columns. */
    && rhythmRule.sel.split(',').filter(sel => /^\.(master-list|emp) > \.master-card \+ \.master-grid$/.test(sel.trim())).length === 2
    && /\.master-grid > \.master-card \+ \.master-card \{\s*margin-top: 0;/.test(listCss)
    && ! /\.master-card \+ \.master-(card|stats)/.test(cashCss)
    && ! /\.master-card \+ \.master-(card|stats)/.test(css),
    'two blocks sharing an edge is not a tighter layout, it is a missing line');

/* ------------------------------- 8. the quick entry dialog (67)
   Quick Entry is the ledger's front door — one bank line, recorded in a few
   seconds — and it asked two questions about the same party: which kind it is,
   and its name as free text. The kinds that have a record to link to now have a
   list to pick from, and the link decides the label:

     `CashflowEntry::partyLinkColumns()` says which column holds each link, and
     every writer aligns the label to the link. A label that disagrees with the
     link puts an entry on a client's statement while the ledger filter for
     "Client" cannot find it — one row answering two questions differently.

   Two of those links are **modes**: "Related To" picks which of client, vendor
   or the head a cash expense was spent under is on screen (`data-party-for`), and
   the ones that are not are hidden *and cleared*, because a hidden select still
   submits and a client left over from the moment before is how an entry lands on
   the wrong party's statement. They stay one at a time because a row linked to a
   client and to a vendor at once sits on two parties' statements and its single
   label can agree with only one of them.

   The **employee** is not a mode: who the money went to is a fact about an entry
   in every mode, and the detailed form has always asked for it that way. Its list
   is on screen always (`#quickEmployee`), which is also what task 60 shipped. */

const partySource = cashflowsModel.slice(cashflowsModel.indexOf('partyLinkColumns'));

const linkedParties = [...partySource.matchAll(/'(client|vendor|employee|office_service)' => '(\w+_id)'/g)]
    .map(m => [m[1], m[2]]);

const pickers = [...cashView.matchAll(/class="master-field party-picker" data-party-for="(\w+)"/g)]
    .map(m => m[1]);

/* Every link the ledger keeps has a list to pick from: client and vendor are
   modes, the employee is its own field. The dialog has one mode more — the head
   a cash expense was spent under — which is not a link (there is no column to
   file it against, so `alignPartyType()` has nothing to say about it). */
check('the dialog offers a list for every link the ledger keeps',
    linkedParties.length === 4
    && linkedParties.every(([party]) => party === 'employee'
        ? /id="quickEmployee" name="employee_id"/.test(cashView)
        : pickers.includes(party))
    && pickers.length === 4
    && pickers.includes('expense'),
    'parties ' + linkedParties.map(p => p[0]).join('/') + ' vs pickers ' + pickers.join('/'));

/* The employee list is a field, not a mode: the person the money went to is a
   fact about the entry whether it was filed against a client, a vendor or a cash
   head, so the office never has to switch the party selector to them to record
   it. The wrapper is asserted exactly — a `hidden`, a `data-party-for` or a
   `@if ($quickPartyType !== 'employee')` on it is the regression. */
check('the employee being paid is a field, not a mode',
    /<div class="master-field">\s*\n\s*<label class="master-label" for="quickEmployee">/.test(cashView)
    && ! /data-party-for="employee"/.test(cashView)
    && ! /\$quickPartyType !== 'employee'/.test(cashView),
    'the office pays people without switching the party selector to them');

check('a cash expense asks what it was for, without pretending to be a link',
    /data-party-for="expense"[\s\S]{0,300}?name="expense_head"/.test(cashView)
    && !/alignPartyType[\s\S]{0,400}'expense' =>/.test(cashflowsModel),
    'the head is typed, the party is linked — the model says so by omitting it');

check('each picker posts the column its party is decided by',
    /* The employee has no picker — it has a field, asserted above. */
    linkedParties.filter(([party]) => pickers.includes(party)).every(([party, column]) =>
        new RegExp('data-party-for="' + party + '"[\\s\\S]{0,600}?name="' + column + '"').test(cashView)),
    'the picker and the column have to be the same pair the model names');

check('one picker is on screen at a time, before any script runs',
    /* Where the value comes from is the next check's business; here it only has
       to be the thing the conditions read. */
    /\$quickPartyType/.test(cashView)
    && /data-party-source/.test(cashView)
    /* Each picker states its own condition — counted together they can both drop
       by one and still agree, which is how a picker that always shows on the
       first render would pass. */
    && pickers.every(party => new RegExp(
        'data-party-for="' + party + '"\\s*\\n\\s*@if \\\(\\$quickPartyType !== \'' + party + '\'\\) hidden @endif').test(cashView)),
    'the server states the first state; the script keeps it in step');

check('and the script hides what it clears',
    /function partyPicker\(\)/.test(cashflowJs)
    && /field\.getAttribute\('data-party-for'\) === wanted/.test(cashflowJs)
    && /field\.hidden = ! ?mine/.test(cashflowJs)
    && /if \(! ?mine\) clear\(field\)/.test(cashflowJs)
    && /data-party-for/.test(cashflowJs),
    'a hidden select still submits — that is how an entry lands on the wrong party');

check('a select2 control is cleared through select2, not behind its back',
    /\.data\('select2'\)/.test(cashflowJs)
    && /val\(''\)\.trigger\('change\.select2'\)/.test(cashflowJs),
    'setting `.value` on a select2-wrapped select leaves the rendered choice on screen');

check('the link decides the label, in every writer',
    /public static function alignPartyType\(array \$data\): array/.test(cashflowsModel)
    && (cashflowsController.match(/CashflowEntry::alignPartyType\(/g) || []).length === 3,
    'quickStore, store and update — three writers, one rule');

check('a picked client is a client entry even when the selector was left alone',
    (() => {
        const body = cashflowsModel.slice(cashflowsModel.indexOf('public static function alignPartyType'));

        return /\$linked === \[\]/.test(body)
            && /array_key_exists\(\$chosen, \$linked\)/.test(body)
            && /array_key_first\(\$linked\)/.test(body);
    })(),
    'nothing linked: the choice stands. A link set: the link wins');

check('the label and the link are held together by a test that runs',
    fs.existsSync(path.join(ROOT, 'tests/Unit/CashflowPartyTest.php'))
    && /test_a_linked_party_is_the_label/.test(fs.readFileSync(path.join(ROOT, 'tests/Unit/CashflowPartyTest.php'), 'utf8'))
    && /test_the_default_first_option_does_not_overrule_the_link/.test(fs.readFileSync(path.join(ROOT, 'tests/Unit/CashflowPartyTest.php'), 'utf8')),
    'php artisan test --filter=CashflowPartyTest');

check('the pickers are lists, not text boxes',
    ['quickClient', 'quickVendor'].every(id =>
        new RegExp('<select class="master-select" id="' + id + '"').test(cashView))
    && /foreach\(\$clients as \$client\)/.test(cashView)
    && /foreach\(\$vendors as \$vendor\)/.test(cashView),
    'a name typed by hand is a name the report cannot group by');

/* ---- a failed save comes back to the dialog it came from ---- */

check('every dialog in the ledger names itself on the way in',
    (cashView.match(/<input type="hidden" name="_dialog" value="\w+">/g) || []).length === 2
    && (documentsView.match(/<input type="hidden" name="_dialog" value="\w+">/g) || []).length === 1,
    'quick entry and the account dialog on the ledger, the filing dialog in the archive');

check('and the page reopens the one the errors belong to',
    /data-open-dialog="\{\{ \$errors->any\(\) \? old\('_dialog'\) : '' \}\}"/.test(cashView)
    && /data-open-dialog="\{\{ \$errors->any\(\) \? old\('_dialog'\) : '' \}\}"/.test(documentsView)
    && /var reopen = marker \? marker\.getAttribute\('data-open-dialog'\) : ''/.test(cashflowJs)
    && /window\.MasterModal\.open\(dialog\)/.test(cashflowJs),
    'the office should not retype a bank line because the amount was missing');

check('and the fields hold what was typed',
    ['entry_date', 'particular', 'amount', 'account_id', 'related_party_name', 'expense_head']
        .every(field => cashView.includes("old('" + field))
    /* The party selector is the one field whose value is page state: the option
       it opens on is the one `$quickPartyType` names, so that is what has to be
       marked selected when the dialog comes back. */
    && /<option value="\{\{ \$key \}\}" @selected\(\$quickPartyType === \$key\)>/.test(cashView)
    && ['client_id', 'vendor_id', 'employee_id'].every(column =>
        new RegExp('name="' + column + '"[\\s\\S]{0,400}?@selected\\(\\(string\\) old\\(\'' + column + '\'\\)').test(cashView)),
    'a dialog that reopens empty is a dialog that lost the work');

/* The dialog's first state is page state, and page state is built by the
   controller: the selector is drawn from the office's own master list, so the
   picker that is on screen has to be the option that list shows first. This
   view used to compute it in a `@php` block a hundred lines above its first
   use, and the page 500'd with `Undefined variable $quickPartyType` on a copy
   that did not carry that block — a stale compiled view is enough, because the
   shell keeps the compiled view and undefined is an `ErrorException`. */
check('the quick dialog opens on the party its selector will show',
    (cashView.match(/\$quickPartyType/g) || []).length >= 4
    && ! /@php[\s\S]{0,300}\$quickPartyType/.test(cashView)
    && /'quickPartyType' => CashflowEntry::partyTypeFor\(/.test(cashflowsController),
    'a value the page must be read top to bottom to find is a value that can be undefined');

check('and it defaults to the list\'s own first key, never a name picked here',
    /is_string\(\$chosen\) && in_array\(\$chosen, \$keys, true\)/.test(cashflowsModel)
    && /return \(string\) \(\$keys\[0\] \?\? ''\);/.test(cashflowsModel),
    'a hard-coded default is a picker that disagrees with the selector above it');

check('a stats row fills its width, whatever number of figures it holds',
    /\.master-stats \{\s*display: grid;\s*grid-template-columns: repeat\(auto-fit, minmax\(200px, 1fr\)\);/.test(layoutCss)
    && ! /repeat\(5, minmax\(0, 1fr\)\)/.test(layoutCss));

/* ---------------------------------------------------------------- report */

const failed = out.filter(([, ok]) => !ok);
out.forEach(([name, ok, detail]) =>
    console.log((ok ? '  ok   ' : '  FAIL ') + name + (ok || !detail ? '' : '  -> ' + detail)));
console.log('\nlist: ' + (out.length - failed.length) + ' passed, ' + failed.length + ' failed');
process.exit(failed.length ? 1 : 0);

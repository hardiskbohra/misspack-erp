/* ==========================================================================
   NOTES CHECK — a private thing, and the six ways it stops being private
   --------------------------------------------------------------------------
   Run:  node tools/checks/notes-check.cjs
   No dependencies. Exits non-zero on failure.

   Notes is the only screen in the application whose whole point is *who may
   read it*: an employee keeps stickies here and so does the office, and the
   failure that matters is not cosmetic — it is one person reading another
   person's notes. So the assertions below are about the ways that breaks:

     - **the reader** — every note is reached through `Note::ownedBy()`, a note
       that is not yours is a 404, and no route in the module takes a user id;
       the employee's menu may name this screen precisely because the screen
       asks the session and nobody else;
     - **the writer** — `NoteIntake` is the only thing that saves a note; the
       owner column is written in exactly one line, in `create()`; the colour
       written is always a colour the vocabulary knows; an unticked pin box
       un-pins the note (the checkbox nobody sends);
     - **the vocabulary** — every colour in `NoteVocabulary::COLOURS` has a rule
       in `notes.css` and a dark-theme value, and no view re-lists the colours;
     - **one query, two readouts** — the board and table share one builder and
       a clone of it, and the figures come from one row of sums;
     - **the page** — the shared shell, the shared drawer, a form for every
       write, and an empty state with a way out;
     - **the module sheet** — it declares no `master-*` class and no list chrome
       (those belong to the surface), and it is loaded where it is used.

   Every source assertion reads the file with its comments stripped: the prose
   in these files explains the rules, and a comment must never answer a check
   either way. (A round-17 guard matched its own docblock and "passed" on the
   sentence that described the bug.)
   ========================================================================== */

'use strict';

const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = relative => fs.readFileSync(path.join(ROOT, relative), 'utf8');
const exists = relative => fs.existsSync(path.join(ROOT, relative));
const plain = text => text.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
const has = (text, needle) => text.includes(needle);
const times = (text, needle) => text.split(needle).length - 1;

let passed = 0;
let failed = 0;
const check = (name, ok, detail = '') => {
    console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${name}${ok || !detail ? '' : ` -> ${detail}`}`);
    ok ? passed++ : failed++;
};

/* ----------------------------------------------------------------- sources */

const controller = plain(read('app/Http/Controllers/NoteController.php'));
const model = plain(read('app/Models/Note.php'));
const vocabulary = plain(read('app/Services/NoteVocabulary.php'));
const filters = plain(read('app/Services/NoteFilters.php'));
const figures = plain(read('app/Services/NoteFigures.php'));
const intake = plain(read('app/Services/NoteIntake.php'));
const indexView = plain(read('resources/views/notes/index.blade.php'));
const editView = plain(read('resources/views/notes/edit.blade.php'));
const card = plain(read('resources/views/notes/partials/note-card.blade.php'));
const sheet = plain(read('public/assets/css/notes.css'));
const script = plain(read('public/assets/js/notes.js'));
const routes = plain(read('routes/web.php'));
const shell = plain(read('resources/views/layouts/app.blade.php'));
const migration = plain(read('database/migrations/2026_10_07_120000_create_notes_table.php'));

/* ------------------------------------------------------ 1. the reader (privacy) */

check('the note table belongs to a person, and goes when they do',
    /Schema::create\('notes'/.test(migration)
    && /foreignId\('user_id'\)->constrained\('users'\)->cascadeOnDelete\(\)/.test(migration),
    'expected a non-null user_id cascading from users');

const ownedBy = model.match(/public function scopeOwnedBy\([\s\S]*?\n    \}/);
check('ownership is a scope, and no owner means no rows',
    !!ownedBy
    && /where\('user_id', \$userId\)/.test(ownedBy[0])
    && /whereRaw\('1 = 0'\)/.test(ownedBy[0]),
    ownedBy ? 'the null-owner branch is missing' : 'scopeOwnedBy not found');

/* Every `Note::query()` in the controller has to grow an `->ownedBy(…)` before
   it can find anything — the module has three builders and all three are
   owned. A builder added without it would read the whole table. */
const builders = [...controller.matchAll(/Note::query\(\)/g)].map(match => match.index);
const unowned = builders.filter(at => ! /^[\s\S]{0,160}?->ownedBy\(/.test(
    controller.slice(at + 'Note::query()'.length)));
check('the controller reads notes only through the owner scope',
    builders.length === 2 && unowned.length === 0,
    `${builders.length} builder(s), ${unowned.length} without ownedBy()`);

const mine = controller.match(/private function mine\([\s\S]*?\n    \}/);
check('one door to one row: an id, looked up inside the owner\'s notes',
    !!mine
    && /ownedBy\(\$request->user\(\)->id\)/.test(mine[0])
    && /findOrFail\(\$id\)/.test(mine[0]),
    mine ? '' : 'mine() not found');

check('and it is the door every action uses — never inline, never bound',
    times(controller, '$this->mine($request, $note)') === 5
    && ! /Note \$note/.test(controller)
    && ! /\$note->user_id/.test(controller),
    `${times(controller, '$this->mine($request, $note)')} call(s), type-hint ${/Note \$note/.test(controller) ? 'present' : 'absent'}`);

const officeStart = routes.indexOf("Route::middleware('office')->group(function () {");
const officeEnd = routes.indexOf('\n    });', officeStart);
const notesStart = routes.indexOf("Route::prefix('notes')->name('notes.')->group(function () {");
check('the notes routes are the one page both halves may open',
    officeStart > -1 && officeEnd > officeStart
    && notesStart > officeEnd
    && routes.indexOf("Route::middleware('auth')->group(function () {") < notesStart,
    `office ${officeStart}–${officeEnd}, notes ${notesStart}`);

const notesGroup = notesStart > -1 ? routes.slice(notesStart, routes.indexOf('\n    });', notesStart)) : '';
check('no route in the module takes a user id — the person is the session',
    notesGroup !== '' && ! /\{user\}/.test(notesGroup) && /\{note\}/.test(notesGroup),
    notesGroup === '' ? 'the notes route group was not found' : notesGroup.slice(0, 80));

check('no note view names its owner or asks for one',
    ! /\$note->user\b/.test(indexView + editView + card)
    && ! /user_id/.test(indexView + editView + card));

/* -------------------------------------------------------- 2. the writer (one) */

check('the intake is the only thing that saves a note',
    ['create', 'update', 'pin', 'fileAway', 'restore', 'delete']
        .every(method => new RegExp(`function ${method}\\(`).test(intake))
    && /\$note->save\(\);/.test(intake)
    && ! /\$note->save\(\)|Note::create\(|\$note->update\(|\$note->delete\(/.test(controller),
    'the controller touches the row itself');

check('and the controller hands every write to it',
    ['create', 'update', 'pin', 'fileAway', 'restore', 'delete']
        .every(method => has(controller, `$this->intake->${method}`)),
    'a write that skipped the intake is a write with no rules');

check('the owner is written once, in create(), from a person and not an id',
    /\$note->user_id = \$owner->id;/.test(intake)
    && times(intake, 'user_id') === 1
    && /public function create\(User \$owner, array \$facts\): Note/.test(intake),
    `${times(intake, 'user_id')} mention(s) of user_id`);

check('a colour the vocabulary does not know is the default colour',
    has(intake, 'NoteVocabulary::normalise(')
    && /return self::hasColour\(\$colour\) \? \$colour : self::DEFAULT_COLOUR;/.test(vocabulary)
    && /Rule::in\(array_keys\(NoteVocabulary::colours\(\)\)\)/.test(controller));

check('and every colour lives in one list — the table carries no default',
    /string\('colour', 20\)->nullable\(\);/.test(migration)
    && ! /string\('colour'[^;]*default\(/.test(migration));

check('an empty body is no body, not a body of spaces',
    /return \$body === '' \? null : \$body;/.test(intake));

check('an unticked pin box un-pins the note',
    /\$validated\['is_pinned'\] = \$request->boolean\('is_pinned'\);/.test(controller)
    && has(intake, "array_key_exists('is_pinned', \$facts)"),
    'a checkbox that is not sent must read as false, not as "unchanged"');

check('clearing a field is different from never mentioning it',
    times(intake, 'array_key_exists(') >= 4);

/* --------------------------------------------------- 3. the vocabulary ↔ css */

const colourBlock = vocabulary.match(/const COLOURS = \[([\s\S]*?)\];/);
const colours = colourBlock ? [...colourBlock[1].matchAll(/'([a-z0-9_]+)'\s*=>/g)].map(m => m[1]) : [];
check('the vocabulary lists colours at all', colours.length >= 4, `${colours.length} colour(s)`);

const missingRules = colours.filter(colour => ! new RegExp(`\\.nt-note--${colour}\\b`).test(sheet));
check('every colour has a rule on the board', missingRules.length === 0, missingRules.join(', '));

const missingDots = colours.filter(colour => ! new RegExp(`\\.nt-dot--${colour}\\b`).test(sheet));
check('and a colour dot on the note card and table', missingDots.length === 0, missingDots.join(', '));

const missingDark = colours.filter(colour => ! new RegExp(`\\[data-theme="dark"\\][^{]*\\.nt-note--${colour}\\b`).test(sheet));
check('and a value for the dark theme, or the colour is invisible there', missingDark.length === 0, missingDark.join(', '));

check('the default colour is one of the colours',
    /const DEFAULT_COLOUR = '([a-z0-9_]+)';/.test(vocabulary)
    && colours.includes(vocabulary.match(/const DEFAULT_COLOUR = '([a-z0-9_]+)';/)[1]));

check('no view re-lists the colours',
    has(indexView, '@foreach ($colourOptions as $key => $label)')
    && has(editView, '@foreach ($colourOptions as $key => $label)')
    && ! /'yellow'/.test(indexView + editView + card));

/* ------------------------------------------- 4. one query, two readouts (the page) */

check('the board and the table are one builder and a clone of it',
    /\$query = \$this->filters->apply\(\s*Note::query\(\)->ownedBy\(\$owner->id\),\s*\$filters\s*\)/.test(controller)
    && /\$board = \(clone \$query\)->deskOrder\(\)->limit\(NoteVocabulary::BOARD_LIMIT\)->get\(\);/.test(controller)
    && /\$notes = \$this->filters->order\(\$query, \$filters\)->paginate\(20\)->withQueryString\(\);/.test(controller));

check('the figures are one row of sums, cloned and de-ordered',
    has(figures, '(clone $query)') && has(figures, '->reorder()')
    && times(figures, 'selectRaw(') >= 5
    && ! /->get\(\)|->count\(\)/.test(figures));

check('state, colour and search are drawer/form filters with removable applied summaries',
    !/stateCounts|withoutState/.test(controller + figures + filters)
    && /'q' => 'Search'/.test(filters)
    && /'state' => 'State'/.test(filters)
    && /'colour' => 'Colour'/.test(filters)
    && ['name="state"', 'name="colour"'].every(name => indexView.includes(name))
    && /<x-list-filter-actions[\s\S]*form-id="notesFiltersForm"[\s\S]*drawer="notesFiltersDrawer"[\s\S]*search-name="q"[\s\S]*:search-value="\$q"/.test(indexView)
    && /name="\{\{ \$searchName \}\}"[\s\S]*form="\{\{ \$formId \}\}"/.test(read('resources/views/components/list-filter-actions.blade.php'))
    && /master-list-applied-chip/.test(indexView)
    && /\$chipUrl\(array_fill_keys\(\$chip\['query'\], null\)\)/.test(indexView),
    'each active criterion, including search, needs its own removable summary');

check('the board is capped, and the page says so',
    has(vocabulary, 'const BOARD_LIMIT = 24;')
    && has(indexView, '$boardIsFull')
    && has(indexView, 'Showing the first {{ number_format($boardLimit) }}'),
    'a capped board that does not say it is capped is a lie about the pile');

check('the filters narrow through the model\'s own scopes, not raw columns',
    ['->onTheDesk()', '->pinned()', '->filedAway()', '->inColour($filters[\'colour\'])', '->editedSince($moment)']
        .every(scope => has(filters, scope))
    && ! /->where\('archived_at'/.test(filters),
    'the module re-writes SQL the model already owns');

const sortBlock = filters.match(/const SORT_SCOPES = \[([\s\S]*?)\];/);
const sortScopes = sortBlock ? [...sortBlock[1].matchAll(/'[a-z0-9_]+'\s*=>\s*'([a-zA-Z]+)'/g)].map(m => m[1]) : [];
const missingScopes = sortScopes.filter(scope => ! new RegExp(`function scope${scope[0].toUpperCase()}${scope.slice(1)}\\(`).test(model));
check('every order a reader can choose is a scope the model owns',
    sortScopes.length >= 3 && missingScopes.length === 0, missingScopes.join(', '));

check('the board keeps its own order, whatever the table is sorted by',
    has(model, 'public function scopeDeskOrder')
    && has(model, "->orderByDesc('is_pinned')")
    && ! has(filters, 'deskOrder'));

const stateWords = filters.match(/const STATE_LABELS = \[([\s\S]*?)\];/);
const stateKeys = stateWords ? [...stateWords[1].matchAll(/'([a-z]+)'\s*=>/g)].map(m => m[1]) : [];
check('every state option the drawer offers is a state the query understands',
    ['desk', 'pinned', 'filed', 'everything'].every(key => stateKeys.includes(key))
    && ['desk', 'pinned', 'filed'].every(key => has(filters, `=== '${key}'`)),
    stateKeys.join(', '));

check('a hand-typed filter value falls back to the default, never to a 500',
    ['$state', '$period', '$sort'].every(name => new RegExp(`array_key_exists\\(\\${name}, self::[A-Z_]+`).test(filters))
    && /! NoteVocabulary::hasColour\(\$colour\)/.test(filters));

check('the periods reach back from the office\'s today, not the server\'s',
    has(filters, 'DateRanges::today()')
    && ['today', 'week', 'month'].every(period => has(filters, `'${period}' =>`)));

/* ---------------------------------------------------------- 5. the page itself */

check('the page is the shared master-list with drawer filters and applied summaries',
    ['master-list', 'master-list-applied', 'master-list-applied-chip', 'list-topbar-filter-card',
        'master-table-wrap', 'master-table', 'master-list-empty']
        .every(className => has(indexView, className))
    && has(indexView, '<x-list-filter-actions')
    && !/class="master-list-chips"/.test(indexView)
    && !/class="master-list-chip\s/.test(indexView));

check('the secondary criteria open in the shared right drawer',
    /<x-list-filter-actions[\s\S]*form-id="notesFiltersForm"[\s\S]*drawer="notesFiltersDrawer"/.test(indexView)
    && has(indexView, '<x-drawer id="notesFiltersDrawer"')
    && has(indexView, '<x-slot:footer>'));

check('state, colour, period and order live together in the filter drawer',
    ['state', 'colour', 'period', 'sort'].every(name => indexView.includes(`name="${name}"`))
    && /<form id="notesFiltersForm" method="GET"[\s\S]*<x-drawer id="notesFiltersDrawer"[\s\S]*<\/x-drawer>\s*<\/form>/.test(indexView)
    && /<x-list-filter-actions[\s\S]*form-id="notesFiltersForm"[\s\S]*search-name="q"/.test(indexView),
    'the selected criteria and search must submit as one form');

check('the applied summary can remove search, state and colour independently',
    ['q', 'state', 'colour'].every(key => filters.includes(`'${key}' =>`))
    && /'query' => \['q'\]/.test(filters)
    && /'query' => \['state'\]/.test(filters)
    && /'query' => \['colour'\]/.test(filters)
    && /\$chipUrl\(array_fill_keys\(\$chip\['query'\], null\)\)/.test(indexView),
    'removing one criterion must preserve the other drawer selections');

check('every write on the page is a form with a token, and a delete is never a link',
    times(indexView + card, '@csrf') >= 3
    && ! /href="\{\{ route\('notes\.(pin|archive|destroy)'/.test(indexView + card + editView));

check('the board card is a link to the note, with no control inside it',
    /<a class="nt-note nt-note--/.test(card)
    && ! /<form|<button/.test(card),
    'a button inside a link is two controls for one click');

check('the card keeps the words\' line breaks, escaped first',
    has(card, '{!! nl2br(e($note->body)) !!}'));

check('the empty state offers a way out',
    has(indexView, 'master-list-empty-actions')
    && has(indexView, 'data-open-note-modal')
    && has(indexView, 'Clear the filters'));

check('the table becomes labelled cards on a phone',
    has(indexView, 'ui-mobile-cards')
    && times(indexView, 'data-label=') >= 4);

check('the module sheet is loaded by both notes screens, and owns no shared class',
    times(indexView, "assets/css/notes.css") === 1
    && times(editView, "assets/css/notes.css") === 1
    && ! /(^|\})\s*\.master-[a-z0-9-]+/m.test(sheet)
    && ! /\.master-list-(?:bar|chip|applied|toolbar|hint|empty)/.test(sheet),
    'a module-local copy of a shared class drifts the day the shared one is fixed');

/* ------------------------------------------------------------------ the inset
   The shared `.master-card` is a surface with a border and a shadow and no
   padding at all, so every card of this module's own owes its own inset — and
   the guideline's number for a card of prose or controls is 20–24px. The card
   that holds the table is the one exception, and it is an exception on purpose:
   its bar and its rows carry the shared list's 16px rhythm and run to the edges
   so the table keeps its column alignment. Getting this wrong is what a reader
   sees as "the cards have no padding". */
const inset = sheet.match(/\.nt \.nt-card \{([^}]*)\}/);
check('a card of this module\'s own carries the guideline\'s inset',
    !!inset && /padding:\s*20px 22px/.test(inset[1]),
    inset ? inset[1].replace(/\s+/g, ' ').trim() : '.nt .nt-card not found');

check('and the card holding the table does not, so the rows keep the list rhythm',
    sheet.includes('.nt-index .nt-table')
    && ! /class="[^"]*nt-card[^"]*master-table-card/.test(indexView)
    && ! /master-table-card[^"]*nt-card/.test(indexView));

check('the composer, the board and the table each sit on the shell\'s own rhythm',
    has(sheet, '.nt .nt-board') && has(sheet, '.nt .nt-card') && has(sheet, '.nt-edit .nt-edit-grid'));

/* ----------------------------------------------------------------- the dialog
   Writing a note is a thing you stop and do; the page it leaves behind is the
   desk you read. So the composer is a dialog, opened from the topbar action,
   the empty state and the list's own toolbar — and it comes back with the
   typing in it when the server rejects a save. */
const modal = indexView.slice(indexView.indexOf('id="noteCreateModal"'));
check('the composer is a dialog, and the page has no inline composer left',
    /<div class="master-modal" id="noteCreateModal"/.test(indexView)
    && /<form method="POST" action="\{\{ route\('notes\.store'\) \}\}">/.test(indexView)
    && ! /noteComposer/.test(indexView)
    && ! /nt-compose/.test(indexView + sheet));

check('and it is opened from every control that offers to write one',
    times(indexView, 'data-open-note-modal') >= 3
    && has(script, "querySelectorAll('[data-open-note-modal]')")
    && has(script, 'window.MasterModal')
    && /assets\/js\/notes\.js/.test(indexView),
    `${times(indexView, 'data-open-note-modal')} opener(s)`);

check('a save that came back with errors reopens it, with the typing kept',
    has(indexView, '<input type="hidden" name="_dialog" value="noteCreateModal">')
    && /data-open-dialog="\{\{ \$errors->any\(\) \? old\('_dialog'\) : '' \}\}"/.test(indexView)
    && /var marker = document\.querySelector\('\[data-open-dialog\]'\);/.test(script)
    && has(script, "reopen === 'noteCreateModal'")
    && ["old('title')", "old('body')", "old('colour'", "old('is_pinned')"].every(kept => indexView.includes(kept)));

/* The dialog wears the shared modal vocabulary — header, heading, close, body,
   footer — rather than a module-local imitation of it. */
check('the dialog wears the shared modal vocabulary',
    ['master-modal-card', 'master-modal-header', 'master-modal-heading', 'master-modal-icon',
        'master-modal-title', 'master-modal-subtitle', 'master-modal-close', 'master-modal-body',
        'master-modal-grid', 'master-modal-footer'].every(className => indexView.includes(className))
    && has(indexView, 'data-close-modal="noteCreateModal"'));

/* ------------------------------------------------------------------- the list
   The table is the working half of the page: it is built to fit as many notes
   on one screen as the words allow. Four columns and no more, one line of the
   note, the pinned mark beside the title, and every action inside a row menu
   instead of three buttons per row. */
const tableStart = indexView.indexOf('<table class="master-table nt-table">');
const table = indexView.slice(tableStart, indexView.indexOf('</table>', tableStart));
const heads = (table.slice(0, table.indexOf('</thead>')).match(/<th /g) || []).length;
check('the list is four columns, and the colour rides on the dot instead of its own column',
    heads === 4
    && /<span class="nt-dot nt-dot--\{\{ \$note->colourKey\(\) \}\}" role="img"/.test(table)
    && ! /<th[^>]*>Colour<\/th>/.test(table),
    `${heads} column(s)`);

check('each row carries one line of the note and nothing more',
    has(sheet, 'white-space: nowrap') && has(sheet, 'text-overflow: ellipsis')
    && /class="nt-cell-sub" title="\{\{ \$note->excerpt\(600\) \}\}"/.test(table)
    && /\{\{ \$note->editedShortLabel\(\) \}\}/.test(table)
    && /public function editedShortLabel\(\)/.test(model));

check('and its actions live in the shared row menu, not three buttons per row',
    heads === 4
    && has(table, '<div class="master-dropdown">')
    && has(table, '<button type="button" class="master-dropdown-toggle"')
    && has(table, '<div class="master-dropdown-menu">')
    && times(table, "route('notes.pin'") === 1
    && times(table, "route('notes.archive'") === 1
    && ! /master-btn/.test(table),
    'the panel is the shared component — never a module-local copy of it');

check('the whole row opens its note, and the controls inside it still work',
    /<tr class="nt-row is-clickable" data-href="\{\{ route\('notes\.edit', \$note\) \}\}">/.test(table)
    && has(sheet, '.nt-index .nt-row.is-clickable')
    && has(script, 'MasterList.rowNavigation')
    && has(script, 'MasterList.gridShadow')
    && times(script, "root: '.nt-index'") === 2);

/* Every class this module's own views wear has to be one its sheet declares —
   the module-local half of design-check's shared-vocabulary rule. The colour
   classes are generated from the vocabulary, so they are checked per key
   above; a class a script toggles is legitimate too. */
const worn = new Set();
for (const match of (indexView + editView + card).matchAll(/class="([^"]*)"/g)) {
    for (const token of match[1].split(/\s+/)) {
        if (/^nt-[a-z0-9-]+$/.test(token)) worn.add(token);
    }
}
const jsClasses = new Set([...script.matchAll(/['"`](nt-[a-z0-9-]+)/g)].map(m => m[1]));
const undressed = [...worn]
    .filter(token => ! new RegExp(`\\.${token}\\b`).test(sheet) && ! jsClasses.has(token))
    .sort();
check('every nt-* class a notes view wears is declared by the notes sheet',
    undressed.length === 0, undressed.join(', '));

/* --------------------------------------------------------------- 6. the shell */

const employeeMenu = shell.slice(shell.indexOf('$employeeItems = ['), shell.indexOf('$sidebarItems = Auth::user()'));
check('an employee keeps notes too, from their own menu',
    /'label' => 'Notes', 'route' => 'notes\.index'/.test(employeeMenu));

const officeMenu = shell.slice(shell.indexOf('$sidebarItems = Auth::user()'));
check('the office does not duplicate the topbar notes door in its long sidebar',
    ! /'section' => 'Personal'/.test(officeMenu)
    && ! /'label' => 'Notes', 'route' => 'notes\.index'/.test(officeMenu));

check('the shell tells the stylesheets which module the page is',
    /request\(\)->routeIs\('notes\.\*'\) => 'notes'/.test(shell));

/* The topbar door, beside the search control. Both halves of the application
   see it — an employee's topbar has no search button at all — so it may not sit
   inside the office-only block, it must be a link (a control that navigates is
   a link, or the keyboard and the middle-click both lose), it must name itself
   in words because it is icon-only, and it must say when it is the current
   page. */
const topbar = shell.slice(shell.indexOf('<div class="topbar-actions">'), shell.indexOf('</header>'));
const quickMenu = read('resources/views/layouts/partials/quick-menu.blade.php');
check('private Notes is in Quick Menu, not a separate topbar action',
    !topbar.includes("route('notes.index')") && topbar.includes("@include('layouts.partials.quick-menu')")
    && quickMenu.includes("route('notes.index')") && quickMenu.includes('@if($quickMenuUser)'),
    'Notes must stay available to both authenticated roles without an extra topbar button');
check('the Notes menu link names itself and marks its current page',
    quickMenu.includes('<span>Notes</span>') && quickMenu.includes('Notes — private to this login')
    && quickMenu.includes("request()->routeIs('notes.*')") && quickMenu.includes('aria-current="page"')
    && quickMenu.includes('fa-regular fa-note-sticky'));

/* An icon button that is an `<a>` keeps the browser's link blue unless the
   class it wears sets a colour — the same control would then be two colours
   depending on its tag. */
const layoutSheet = plain(read('public/assets/css/app-layout.css'));
const topbarBtn = layoutSheet.match(/\.topbar-btn \{[\s\S]*?\}/);
check('the shell\'s topbar button gives an anchor the theme\'s colour, not the browser link blue',
    !!topbarBtn && /color: var\(--text-primary\)/.test(topbarBtn[0]),
    topbarBtn ? topbarBtn[0].replace(/\s+/g, ' ').slice(0, 90) : '.topbar-btn not found');

check('and the current page is marked with the shell\'s own accent chip',
    /\.topbar-btn\[aria-current="page"\] \{[\s\S]*?background: var\(--accent-light\);[\s\S]*?color: var\(--accent\);/.test(layoutSheet));


check('all seven doors are registered, with the verbs they claim',
    /Route::get\('\/', \[NoteController::class, 'index'\]\)->name\('index'\)/.test(notesGroup)
    && /Route::post\('\/', \[NoteController::class, 'store'\]\)->name\('store'\)/.test(notesGroup)
    && /Route::get\('\/\{note\}\/edit', \[NoteController::class, 'edit'\]\)->name\('edit'\)/.test(notesGroup)
    && /Route::put\('\/\{note\}', \[NoteController::class, 'update'\]\)->name\('update'\)/.test(notesGroup)
    && /Route::patch\('\/\{note\}\/pin', \[NoteController::class, 'pin'\]\)->name\('pin'\)/.test(notesGroup)
    && /Route::patch\('\/\{note\}\/archive', \[NoteController::class, 'archive'\]\)->name\('archive'\)/.test(notesGroup)
    && /Route::delete\('\/\{note\}', \[NoteController::class, 'destroy'\]\)->name\('destroy'\)/.test(notesGroup),
    notesGroup.slice(0, 120));

/* ------------------------------------------------------------- 7. the paperwork */

check('the filter drawer is on the shared-drawer contract list',
    has(read('tools/checks/ui-components-check.cjs'), "'resources/views/notes/index.blade.php'"));

check('the module is written down',
    exists('docs/notes-module.md')
    && /tools\/checks\/notes-check\.cjs/.test(read('docs/notes-module.md'))
    && /NoteIntake/.test(read('docs/notes-module.md'))
    && /NoteVocabulary/.test(read('docs/notes-module.md')));

check('the check itself is listed with its siblings',
    /notes-check\.cjs/.test(read('tools/checks/README.md')));

/* A source check reads the SQL, not what the SQL says: that a missing owner
   matches no rows, and that a hand-typed filter falls back, are questions only
   a running test can answer. */
check('the rules a source check cannot prove are held by a test',
    exists('tests/Unit/NotesRulesTest.php')
    && /NotesRulesTest/.test(read('docs/notes-module.md'))
    && /1 = 0/.test(read('tests/Unit/NotesRulesTest.php')));

/* The employee workspace doc lists their menu item by item; a menu that grew
   without the map being redrawn is a map nobody can use. */
check('the employee workspace doc names the notes screen',
    /Notes/.test(read('docs/employee-workspace.md')));

/* ---------------------------------------------------------------- report */

console.log(`\nnotes: ${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);

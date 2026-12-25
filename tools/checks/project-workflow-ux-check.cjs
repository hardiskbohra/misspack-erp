'use strict';
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const exists = file => fs.existsSync(path.join(root, file));
const show = read('resources/views/projects/show.blade.php');
const adminControls = read('resources/views/projects/partials/admin-controls.blade.php');
const overview = read('resources/views/projects/partials/record-overview.blade.php');
const payments = read('resources/views/projects/partials/record-money.blade.php');
const closure = read('resources/views/projects/partials/financial-closure.blade.php');
const shipment = read('resources/views/shipments/show.blade.php');
const layout = read('resources/views/layouts/app.blade.php');
const routes = read('routes/web.php');
let passed = 0;
let failed = 0;
function check(label, value) {
    if (value) { passed++; console.log(`PASS ${label}`); }
    else { failed++; console.error(`FAIL ${label}`); }
}

check('the project record has no workflow command-centre panel or internal controls',
    !show.includes("projects.partials.record-workflow")
    && !show.includes('project-panel-workflow')
    && !adminControls.includes('workflow-action')
    && !exists('resources/views/projects/partials/record-workflow.blade.php'));
check('administrator state opens in a short, permission-scoped modal',
    adminControls.includes("canOverrideProjects()")
    && adminControls.includes('class="master-modal project-admin-modal"')
    && adminControls.includes('role="dialog"')
    && adminControls.includes('manual_status')
    && adminControls.includes('manual_progress_percent')
    && adminControls.includes('name="reason"')
    && adminControls.includes('Save changes')
    && show.includes('data-modal-open="project-admin-controls"')
    && show.includes("projects.partials.admin-controls")
    && !overview.includes("projects.partials.admin-controls"));
check('financial closure is off overview and remains under Payments',
    !overview.includes("projects.partials.financial-closure")
    && payments.includes("projects.partials.financial-closure"));
check('financial closure offers distinct confirmed close, outstanding and reopen actions',
    closure.includes("route('projects.closures.close'")
    && closure.includes("route('projects.closures.close-outstanding'")
    && closure.includes("route('projects.closures.reopen'")
    && closure.includes('closure_confirmation')
    && closure.includes('risk_acknowledgement')
    && closure.includes('reopen_confirmation'));
check('shipment status warnings remain visible outside retired workflow bypass forms',
    layout.includes("session('shipment_readiness_warning')")
    && layout.includes('Shipment readiness warning')
    && !shipment.includes('workflow-gate-override')
    && !shipment.includes('Record bypass'));
check('the project view remains a URL-linked set of tabs with unknown-key fallback',
    show.includes('class="master-tabs"')
    && routes.includes('projects.admin-state')
    && !/['"]workflow['"]\s*=>\s*['"]Workflow/.test(read('app/Http/Controllers/ProjectController.php')));

console.log(`\nProject record UX after workflow retirement: ${passed} passed, ${failed} failed`);
if (failed) process.exit(1);

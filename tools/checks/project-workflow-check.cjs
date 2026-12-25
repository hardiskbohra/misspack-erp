'use strict';
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const exists = file => fs.existsSync(path.join(root, file));
const routes = read('routes/web.php');
const routeNames = [...routes.matchAll(/->name\('([^']+)'\)/g)].map(match => match[1]);
const projectController = read('app/Http/Controllers/ProjectController.php');
const projectAdmin = read('app/Http/Controllers/ProjectAdminController.php');
const adminState = read('app/Services/ProjectAdminState.php');
const projectView = read('resources/views/projects/show.blade.php');
const closure = read('app/Services/ProjectFinancialClosure.php');
const dispatch = read('app/Services/ShipmentDispatchAuthorization.php');
const shipmentController = read('app/Http/Controllers/ShipmentController.php');
let passed = 0;
let failed = 0;
function check(label, value) {
    if (value) { passed++; console.log(`PASS ${label}`); }
    else { failed++; console.error(`FAIL ${label}`); }
}

const retiredFiles = [
    'app/Http/Controllers/ProjectWorkflowController.php',
    'app/Http/Controllers/ProjectApprovalController.php',
    'app/Http/Controllers/ProjectQualityInspectionController.php',
    'app/Http/Controllers/ProjectCoordinatorQueueController.php',
    'app/Http/Controllers/ProjectExceptionController.php',
    'app/Http/Controllers/WorkflowSettingController.php',
    'resources/views/projects/partials/record-workflow.blade.php',
    'resources/views/projects/partials/workflow-matrix.blade.php',
    'resources/views/projects/work-queue.blade.php',
    'resources/views/projects/exceptions.blade.php',
    'resources/views/settings/workflow.blade.php',
];
check('internal workflow action controllers and screens are retired', retiredFiles.every(file => !exists(file)));
check('workflow action route families are absent while client decisions remain',
    ['projects.workflow.', 'projects.quality-inspections.', 'projects.exceptions.', 'projects.work-queue.', 'settings.workflow']
        .every(prefix => !routeNames.some(name => name.startsWith(prefix)))
    && !routeNames.some(name => name.startsWith('projects.approvals.') && name !== 'projects.approvals.decision')
    && routeNames.includes('projects.approvals.decision')
    && routes.includes("->name('client-portal.')"));

const showTabs = projectController.match(/private const SHOW_TABS = \[([\s\S]*?)\n    \];/)?.[1] || '';
check('legacy workflow tab URLs fall back to the project overview',
    !/'workflow'\s*=>/.test(showTabs)
    && /array_key_exists\(\$tab, self::SHOW_TABS\) \? \$tab : 'overview'/.test(projectController));
check('explicit legacy workflow start remains available; normal project creation does not invoke it',
    /public function start\(/.test(read('app/Services/ProjectWorkflowExecution.php'))
    && read('tests/Integration/ProjectWorkflowExecutionTest.php').includes('test_start_is_idempotent_and_cancelled_products_do_not_get_new_lanes')
    && read('tests/Integration/ProjectAdminControlsTest.php').includes('test_full_and_quick_create_do_not_start_new_workflow_instances')
    && !projectController.includes('ProjectWorkflowExecution'));
check('legacy workflow recalculation does not publish project status or progress',
    !/\$project->(?:fill|forceFill|update)\(/.test(read('app/Services/ProjectWorkflowExecution.php'))
    && read('app/Services/ProjectWorkflowExecution.php').includes('Workflow snapshots are retained for historical context only'));

check('administrator state controls are permission-checked, audited and serialized',
    routeNames.includes('projects.admin-state')
    && projectAdmin.includes('canOverrideProjects()')
    && ['manual_status', 'manual_progress_percent', 'admin_state_changed'].every(value => adminState.includes(value))
    && adminState.includes('lockForUpdate()')
    && projectView.includes("projects.partials.admin-controls"));
check('project closure snapshots are financial-only and workflow independent',
    closure.includes("'open_operational_steps' => []")
    && closure.includes("'workflow_retired' => true")
    && closure.includes("$snapshot['operationally_ready'] = true")
    && routeNames.includes('projects.closures.close')
    && routeNames.includes('projects.closures.close-outstanding')
    && routeNames.includes('projects.closures.reopen'));

check('current shipment assessment keeps identity and quantity as explicit blockers',
    dispatch.includes('inspectCurrent(Shipment $shipment')
    && dispatch.includes("is not linked to a project product.', true")
    && dispatch.includes("must have a positive shipment quantity.', true")
    && dispatch.includes("does not belong to this project. Choose the matching project product.', true"));
check('empty shipment product lists warn without blocking status changes',
    dispatch.includes('if ($lineCount === 0)')
    && dispatch.includes("$addIssue('No shipment product lines are recorded. Add them if this shipment carries goods.');")
    && !dispatch.includes("$addIssue('Add at least one project product line with a positive quantity before dispatch.', true)"));
check('shipment updates block only classified issues and flash advisory readiness separately',
    shipmentController.includes("$blockingIssues = (array) ($assessment['blocking_issues'] ?? [])")
    && shipmentController.includes("'status' => implode(' ', $blockingIssues)")
    && shipmentController.includes("$assessment['warnings']")
    && shipmentController.includes("shipment_readiness_warning"));
check('workflow-free dispatch keeps quality, packing, approval, document and balance findings visible',
    dispatch.includes("'A current passing QC sample inspection is required")
    && dispatch.includes("'Artwork and PPS approvals are not complete")
    && dispatch.includes("'No confirmed Packaging List is linked")
    && dispatch.includes("'paperwork'=>['complete'=>$missingPaperwork === []")
    && shipmentController.includes('dispatchBalanceWarning'));

console.log(`\nProject workflow retirement: ${passed} passed, ${failed} failed`);
if (failed) process.exit(1);

'use strict';
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const guidance = read('app/Services/ProjectWorkflowGuidance.php');
const shipmentDocuments = read('app/Services/ShipmentDocuments.php');
const dispatch = read('app/Services/ShipmentDispatchAuthorization.php');
const routes = read('routes/web.php');
let passed = 0;
let failed = 0;
function check(label, value) {
    if (value) { passed++; console.log(`PASS ${label}`); }
    else { failed++; console.error(`FAIL ${label}`); }
}

check('legacy guidance no longer points at a retired workflow tab or action',
    !/tab'\s*=>\s*'workflow'/.test(guidance)
    && !/tab=workflow|#workflow-/.test(guidance)
    && !/projects\.workflow\.(?:steps|gates|evaluate)/.test(guidance));
check('project and commercial guidance points to current project and invoice records',
    guidance.includes("route('projects.show', ['project' => $project, 'tab' => 'products'])")
    && guidance.includes("route('projects.show', ['project' => $project, 'tab' => 'invoices'])")
    && guidance.includes("route('projects.edit', $project)")
    && guidance.includes("route('projects.show', $project)"));
check('dispatch guidance opens the shipment or creates a partial shipment in Planning',
    guidance.includes("route('shipments.show', $dispatchShipment)")
    && guidance.includes("route('shipments.create', $context)")
    && guidance.includes('Review the shipment readiness warning'));
check('dispatch evidence remains advisory except for product identity and quantity on present lines',
    guidance.includes('remain advisory')
    && guidance.includes('Any product lines present still need valid project-product identity and positive quantities')
    && guidance.includes('an empty product list remains a readiness warning, not a status blocker')
    && dispatch.includes('blocking_issues')
    && dispatch.includes("must have a positive shipment quantity.', true"));
check('mandatory dispatch document requirements remain defined in the shipment source',
    shipmentDocuments.includes("OfficeSetting::workflow()['documents']")
    && dispatch.includes('$this->documents->summary($shipment, $lockSources)')
    && routes.includes("Route::resource('shipments'"));

console.log(`\nLegacy workflow guidance: ${passed} passed, ${failed} failed`);
if (failed) process.exit(1);

'use strict';
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const exists = file => fs.existsSync(path.join(root, file));
const walk = dir => fs.readdirSync(path.join(root, dir), { withFileTypes: true }).flatMap(entry => {
    const file = path.join(dir, entry.name);
    return entry.isDirectory() ? walk(file) : [file];
});
const runtimeFiles = ['app', 'resources/views', 'routes', 'public/assets/js', 'public/assets/css']
    .flatMap(walk).filter(file => /\.(php|blade\.php|js|css)$/.test(file));
const runtime = runtimeFiles.map(read).join('\n');
const projectController = read('app/Http/Controllers/ProjectController.php');
const adminController = read('app/Http/Controllers/ProjectAdminController.php');
const adminState = read('app/Services/ProjectAdminState.php');
const execution = read('app/Services/ProjectWorkflowExecution.php');
const migration = read('database/migrations/2026_10_20_140000_remove_milestones_and_manual_progress.php');
const projectForm = read('resources/views/projects/form.blade.php');
const projectModel = read('app/Models/Project.php');
const routes = read('routes/web.php');
let passed = 0;
let failed = 0;
function check(label, value) {
    if (value) { passed++; console.log(`PASS ${label}`); }
    else { failed++; console.error(`FAIL ${label}`); }
}

check('milestone model, controller and project/portal panels are retired',
    !exists('app/Models/ProjectMilestone.php')
    && !exists('app/Http/Controllers/ProjectMilestoneController.php')
    && !exists('resources/views/projects/partials/milestones-tab.blade.php')
    && !exists('resources/views/projects/partials/milestone-product-block.blade.php')
    && !exists('resources/views/client_portal/projects/partials/milestone-product-block.blade.php'));
check('runtime sources contain no milestone feature hooks', !/milestone|pmile/i.test(runtime));
check('deployment migration retires milestone and tracking/reported-progress data only',
    migration.includes("Schema::dropIfExists('project_milestones')")
    && migration.includes("dropColumn('progress_percent')")
    && migration.includes("dropColumn('reported_progress')")
    && !/Schema::table\('projects'[\s\S]{0,300}?dropColumn/.test(migration));
check('normal project create/edit forms cannot write execution state',
    !/name="(?:status|stage|progress_percent|manual_status|manual_progress_percent)"/.test(projectForm)
    && !/status|progress_percent/.test(projectController.slice(
        projectController.indexOf('private function validatedData('),
        projectController.indexOf('private function sharedData('))));
check('published project overrides have one permission-checked, audited write path',
    routes.includes("name('projects.admin-state')")
    && adminController.includes('canOverrideProjects()')
    && ['manual_status', 'manual_progress_percent', 'admin_state_changed', 'lockForUpdate()']
        .every(value => adminState.includes(value)));
check('legacy workflow snapshots do not publish project state',
    !/\$project->(?:fill|forceFill|update)\(/.test(execution)
    && execution.includes('Workflow snapshots are retained for historical context only'));
const projectFillable = projectModel.match(/\$fillable\s*=\s*\[([\s\S]*?)\];/)?.[1] || '';
check('project state is excluded from generic mass assignment',
    ['status', 'stage', 'progress_percent', 'completed_at'].every(field => !projectFillable.includes(`'${field}'`)));
check('new projects do not automatically start retained legacy workflows',
    !projectController.includes('ProjectWorkflowExecution'));

console.log(`Project state and simplification checks passed (${passed}/8).`);
if (failed) process.exit(1);

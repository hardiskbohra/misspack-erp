'use strict';
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const exists = file => fs.existsSync(path.join(root, file));
const closure = read('app/Services/ProjectFeedbackClosure.php');
const notifications = read('app/Services/ProjectWorkflowNotifications.php');
const financial = read('app/Services/ProjectFinancialClosure.php');
const command = read('app/Console/Commands/AutomateProjectFeedbackClosure.php');
const schedule = read('routes/console.php');
const routes = read('routes/web.php');
const projectController = read('app/Http/Controllers/ProjectController.php');
const docs = read('docs/project-execution-workflow.md');
let passed = 0;
let failed = 0;
function check(label, value) {
    if (value) { passed++; console.log(`PASS ${label}`); }
    else { failed++; console.error(`FAIL ${label}`); }
}

check('close-out feedback automation is confined to legacy workflow steps',
    closure.includes("GATE = 'feedback_closure'")
    && closure.includes("ProjectFinancialClosure::GATE")
    && closure.includes('function runScheduled()')
    && closure.includes("where('status', '!=', 'cancelled')")
    && financial.includes("'workflow_retired' => true"));
check('the close-out request snapshot records response and follow-up ownership',
    ['request_state', 'response_id', 'response_band', 'open_action_ids', 'resolved_action_ids']
        .every(key => closure.includes(`'${key}'`))
    && closure.includes('FeedbackRequest::KIND_CLOSE_OUT')
    && closure.includes('FeedbackRequest::MAX_REMINDERS'));
check('reminders are elapsed-time based and bounded',
    closure.includes('FIRST_REMINDER_DAYS = 3')
    && closure.includes('SECOND_REMINDER_DAYS = 7')
    && closure.includes('reminderDue')
    && closure.includes('canRemind()'));
check('scheduled automation runs before briefings and cannot overlap',
    schedule.includes("projects:feedback-closure')->dailyAt('09:00')->withoutOverlapping()")
    && schedule.indexOf('projects:feedback-closure') < schedule.indexOf('office:briefings')
    && command.includes('ProjectFeedbackClosure $closure')
    && command.includes('ProjectWorkflowNotifications $notifications'));
check('new project records do not start the legacy workflow that makes them eligible',
    !projectController.includes('ProjectWorkflowExecution')
    && !projectController.includes('ProjectFeedbackClosure'));
check('workflow notifications point to active project and Feedback destinations',
    notifications.includes("route('projects.show', $project)")
    && notifications.includes("route('feedback.show'")
    && !/tab'\s*=>\s*'workflow'/.test(notifications));
check('retired internal closure and approval actions remain absent while the client route survives',
    !exists('app/Http/Controllers/ProjectWorkflowController.php')
    && !exists('resources/views/projects/partials/record-workflow.blade.php')
    && !routes.includes("name('projects.workflow.financial-closure.close')")
    && routes.includes("->name('client-portal.')")
    && routes.includes("name('projects.approvals.decision')"));
check('documentation describes legacy-only feedback automation and retirement',
    docs.includes('only for **existing legacy workflow instances**')
    && docs.includes('New project creation no longer makes projects eligible'));

console.log(`\nLegacy feedback closure: ${passed} passed, ${failed} failed`);
if (failed) process.exit(1);

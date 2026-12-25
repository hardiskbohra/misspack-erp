<?php

namespace Tests\Integration;

use App\Models\Client;
use App\Models\ClientPortalUser;
use App\Models\Project;
use App\Models\ProjectAttachment;
use App\Models\ProjectException;
use App\Models\ProjectFinancialClosure;
use App\Models\ProjectLog;
use App\Models\ProjectProduct;
use App\Models\ProjectQualityInspection;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\ProjectAdminState;
use App\Services\ProjectApprovals;
use App\Services\ProjectFinancialClosure as ProjectFinancialClosureService;
use App\Services\ProjectOperationalReadiness;
use App\Services\ProjectWorkflowExecution;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\IsolatedDatabase;
use Tests\TestCase;

/** Project-owned state and closure controls after retirement of internal workflow screens. */
class ProjectAdminControlsTest extends TestCase
{
    use IsolatedDatabase;

    private User $admin;
    private Project $project;
    private ProjectProduct $product;
    private SalesInvoice $scopeInvoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedDatabase();
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]), Artisan::output());
        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();

        $this->admin = User::create([
            'name' => 'Administrator', 'email' => 'project-admin@example.test',
            'password' => 'fixture', 'role' => 'admin', 'access_profile' => 'full',
        ]);
        $client = Client::create(['client_number' => 'ADMIN-CLIENT', 'company_name' => 'Fictional client']);
        $this->project = Project::forceCreate([
            'project_number' => 'ADMIN-PROJECT', 'client_id' => $client->id,
            'name' => 'Fictional project', 'status' => 'planned', 'stage' => 'setup', 'currency' => 'INR',
        ]);
        $this->product = ProjectProduct::create([
            'project_id' => $this->project->id, 'product_name' => 'Carton', 'quantity' => 10,
        ]);
        $this->scopeInvoice = SalesInvoice::create([
            'invoice_number' => 'ADMIN-SCOPE-PI', 'invoice_type' => 'proforma', 'status' => 'draft',
            'project_id' => $this->project->id, 'client_id' => $client->id,
            'client_company_name' => 'Fictional client', 'currency' => 'INR', 'total_amount' => 0,
        ]);
        $this->scopeInvoice->items()->create([
            'project_product_id' => $this->product->id, 'product_name' => 'Carton', 'quantity' => 10,
        ]);

        // This fixture is historical evidence. New projects no longer start a workflow.
        app(ProjectWorkflowExecution::class)->start($this->project, $this->admin->id);
        $this->actingAs($this->admin);
    }

    private function state(array $values = []): \Illuminate\Testing\TestResponse
    {
        return $this->from('/projects/'.$this->project->id)->patch('/projects/'.$this->project->id.'/admin-state', array_replace([
            'manual_status' => 'on_hold', 'manual_progress_percent' => '73',
            'reason' => 'Administrator reviewed the current execution position.',
        ], $values));
    }

    private function closeOutstanding(array $values = [], ?Project $project = null): \Illuminate\Testing\TestResponse
    {
        $project ??= $this->project;
        return $this->from('/projects/'.$project->id.'?tab=overview')->post(route('projects.closures.close-outstanding', $project), array_replace([
            'reason' => 'Work and outstanding balances will be followed up by the accounts team.',
            'risk_acknowledgement' => '1',
            'expected_resolution_date' => now()->addDays(30)->toDateString(),
        ], $values));
    }

    private function closeComplete(array $values = [], ?Project $project = null): \Illuminate\Testing\TestResponse
    {
        $project ??= $this->project;
        return $this->from('/projects/'.$project->id.'?tab=overview')->post(route('projects.closures.close', $project), array_replace([
            'reason' => 'The current project balances have been reviewed and reconciled.',
            'closure_confirmation' => '1',
        ], $values));
    }

    public function test_administrator_state_is_separate_from_historical_workflow_calculation(): void
    {
        $workflow = $this->project->workflow;
        $calculatedBefore = $workflow->calculated_progress;
        $priorStatus = $this->project->fresh()->status;
        $priorProgress = $this->project->fresh()->progress_percent;

        $this->state()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('on_hold', $this->project->fresh()->status);
        $this->assertSame(73, $this->project->fresh()->progress_percent);
        $this->assertSame(73, $this->project->fresh()->manual_progress_percent);
        $this->assertSame($calculatedBefore, $workflow->fresh()->calculated_progress);

        app(ProjectWorkflowExecution::class)->recalculate($workflow->fresh());
        $this->assertSame('on_hold', $this->project->fresh()->status);
        $this->assertSame(73, $this->project->fresh()->progress_percent);
        $this->assertSame($calculatedBefore, $workflow->fresh()->calculated_progress);
        $this->get('/projects/'.$this->project->id)->assertOk()
            ->assertSee('73%')->assertSee('Administrator-set')->assertSee('Administrator controls')
            ->assertSee('data-modal-open="project-admin-controls"', false)
            ->assertDontSee('Financial closure')->assertDontSee('Workflow command centre');
        $this->get('/projects/'.$this->project->id.'?tab=payments')->assertOk()
            ->assertSee('Financial closure');

        $log = $this->project->logs()->where('event_type', 'admin_state_changed')->firstOrFail();
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertStringContainsString('reviewed', $log->description);
        $this->assertSame(73, $log->new_values['manual_progress_percent']);
        $this->assertFalse($log->is_public);

        // A zero is an explicit override; an empty field restores the saved prior value.
        $this->state(['manual_status' => 'on_hold', 'manual_progress_percent' => '0'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->project->fresh()->progress_percent);
        $this->state(['manual_status' => 'on_hold', 'manual_progress_percent' => ''])->assertSessionHasNoErrors();
        $this->assertSame($priorProgress, $this->project->fresh()->progress_percent);
        $this->state(['manual_status' => '', 'manual_progress_percent' => ''])->assertSessionHasNoErrors();
        $this->assertSame($priorStatus, $this->project->fresh()->status);
        $this->assertNull($this->project->fresh()->manual_status);
        $this->assertNull($this->project->fresh()->manual_progress_percent);
    }

    public function test_manual_state_rejects_closure_labels_invalid_percentages_and_missing_reason(): void
    {
        $before = $this->project->fresh()->only(['status', 'stage', 'progress_percent']);
        $this->state(['manual_status' => 'closed'])->assertSessionHasErrors('manual_status');
        $this->state(['manual_status' => 'closed_with_outstanding_financials'])->assertSessionHasErrors('manual_status');
        $this->state(['manual_progress_percent' => '-1'])->assertSessionHasErrors('manual_progress_percent');
        $this->state(['manual_progress_percent' => '101'])->assertSessionHasErrors('manual_progress_percent');
        $this->state(['manual_progress_percent' => '12.5'])->assertSessionHasErrors('manual_progress_percent');
        $this->state(['reason' => 'short'])->assertSessionHasErrors('reason');
        $this->assertSame($before, $this->project->fresh()->only(['status', 'stage', 'progress_percent']));
        $this->assertSame(0, $this->project->logs()->where('event_type', 'admin_state_changed')->count());

        $this->state(['manual_status' => 'completed', 'manual_progress_percent' => '100'])->assertSessionHasNoErrors();
        $this->assertSame('completed', $this->project->fresh()->status);
        $this->assertSame(100, $this->project->fresh()->progress_percent);
    }

    public function test_sensitive_controls_require_manager_permission_at_the_route_and_service_boundaries(): void
    {
        $limited = User::create([
            'name' => 'Project operator', 'email' => 'project-limited@example.test', 'password' => 'fixture',
            'role' => 'admin', 'access_profile' => 'custom', 'permissions' => ['projects.view', 'projects.manage'],
        ]);
        $this->actingAs($limited);
        $this->state()->assertForbidden();
        $this->closeOutstanding()->assertForbidden();
        $this->get('/projects/'.$this->project->id)->assertOk()->assertDontSee('Administrator controls');
        try {
            app(ProjectFinancialClosureService::class)->close(
                $this->project, (int) $limited->id, true,
                'The unfinished work and balances remain with the accounts team.', now()->addDays(30)->toDateString()
            );
            $this->fail('Outstanding closure requires the sensitive project-override permission.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $other = User::create([
            'name' => 'Other role', 'email' => 'project-other@example.test', 'password' => 'fixture',
            'role' => 'other', 'access_profile' => 'full',
        ]);
        $this->actingAs($other);
        $statusBefore = $this->project->fresh()->status;
        $this->state()->assertForbidden();
        $this->closeOutstanding()->assertForbidden();
        $this->assertSame($statusBefore, $this->project->fresh()->status);
        $this->assertDatabaseCount('project_financial_closures', 0);
    }

    public function test_outstanding_closure_is_distinct_audited_and_reopenable_without_changing_money(): void
    {
        $invoice = SalesInvoice::create([
            'invoice_number' => 'ADMIN-PI', 'invoice_type' => 'proforma', 'status' => 'sent',
            'public_token' => 'admin-fixture-invoice', 'client_id' => $this->project->client_id,
            'project_id' => $this->project->id, 'currency' => 'INR', 'total_amount' => '125.574',
        ]);
        $beforeInvoice = $invoice->fresh()->only(['status', 'total_amount', 'amount_paid']);
        $this->state(['manual_status' => '', 'manual_progress_percent' => '42'])->assertSessionHasNoErrors();

        $this->closeComplete()->assertSessionHasErrors('closure_confirmation');
        $this->closeComplete(['closure_confirmation' => '1'])->assertSessionHasErrors('closure');
        $this->closeOutstanding(['risk_acknowledgement' => ''])->assertSessionHasErrors('risk_acknowledgement');
        $this->closeOutstanding(['expected_resolution_date' => ''])->assertSessionHasErrors('expected_resolution_date');
        $this->assertDatabaseCount('project_financial_closures', 0);

        $this->closeOutstanding()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(ProjectFinancialClosure::TYPE_OUTSTANDING, $this->project->fresh()->status);
        $this->assertSame(42, $this->project->fresh()->progress_percent);
        $this->assertNotNull($this->project->fresh()->completed_at);
        $closure = ProjectFinancialClosure::query()->firstOrFail();
        $this->assertSame(ProjectFinancialClosure::TYPE_OUTSTANDING, $closure->closure_type);
        $this->assertSame($this->admin->id, $closure->approved_by);
        $this->assertTrue($closure->financial_snapshot['has_outstanding_financials']);
        $this->assertSame([], $closure->financial_snapshot['open_operational_steps']);
        $this->assertTrue($closure->financial_snapshot['workflow_retired']);
        $this->assertEqualsWithDelta(125.574, $closure->financial_snapshot['totals']['receivables']['INR'], 0.000001);
        $this->assertSame($beforeInvoice, $invoice->fresh()->only(['status', 'total_amount', 'amount_paid']));

        app(ProjectWorkflowExecution::class)->recalculate($this->project->workflow->fresh());
        $this->assertSame(ProjectFinancialClosure::TYPE_OUTSTANDING, $this->project->fresh()->status);
        $this->get('/projects/'.$this->project->id.'?tab=payments')->assertOk()
            ->assertSee('Closed with outstanding financials')->assertSee('remain active')
            ->assertDontSee('Workflow command centre');
        $this->closeOutstanding()->assertSessionHasErrors('closure');
        $this->post(route('projects.closures.reopen', $this->project), [
            'reason' => 'Reopen for ongoing delivery and accounting review.',
        ])->assertSessionHasErrors('reopen_confirmation');
        $this->post(route('projects.closures.reopen', $this->project), [
            'reason' => 'Reopen for ongoing delivery and accounting review.', 'reopen_confirmation' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('planned', $this->project->fresh()->status);
        $this->assertSame(42, $this->project->fresh()->progress_percent);
        $this->assertDatabaseCount('project_financial_closures', 2);
        $this->assertSame(ProjectFinancialClosure::TYPE_REOPENED, ProjectFinancialClosure::latest('id')->firstOrFail()->closure_type);
        $this->assertSame($beforeInvoice, $invoice->fresh()->only(['status', 'total_amount', 'amount_paid']));
    }

    public function test_financially_complete_closure_preserves_manual_state_until_reopening(): void
    {
        $priorStatus = $this->project->fresh()->status;
        $this->state()->assertRedirect()->assertSessionHasNoErrors();
        $this->closeComplete()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('closed', $this->project->fresh()->status);
        $this->assertSame('on_hold', $this->project->fresh()->manual_status);
        $this->assertSame(73, $this->project->fresh()->manual_progress_percent);

        $this->state(['manual_status' => 'on_hold', 'manual_progress_percent' => 64])->assertSessionHasErrors('manual_status');
        $this->assertSame('closed', $this->project->fresh()->status);
        $this->assertSame(73, $this->project->fresh()->progress_percent);
        $this->post(route('projects.closures.reopen', $this->project), [
            'reason' => 'The project needs further work.', 'reopen_confirmation' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('on_hold', $this->project->fresh()->status);
        $this->assertSame(73, $this->project->fresh()->progress_percent);
        $this->assertSame('on_hold', $this->project->fresh()->manual_status);
        $this->state(['manual_status' => '', 'manual_progress_percent' => ''])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->project->fresh()->manual_status);
        $this->assertNull($this->project->fresh()->manual_progress_percent);
        $this->assertSame($priorStatus, $this->project->fresh()->status);
    }

    public function test_full_and_quick_create_do_not_start_new_workflow_instances(): void
    {
        $workflowCount = DB::table('project_workflows')->count();
        $clientId = (int) $this->project->client_id;

        $this->post(route('projects.store'), [
            'project_number' => 'ADMIN-CREATED-FULL', 'client_id' => $clientId,
            'name' => 'Full-form project', 'priority' => 'normal', 'health' => 'green',
            'start_date' => today()->toDateString(), 'target_date' => today()->addDays(30)->toDateString(),
            'currency' => 'INR', 'show_client_portal' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $full = Project::query()->where('project_number', 'ADMIN-CREATED-FULL')->firstOrFail();
        $this->assertNull($full->workflow);

        $this->post(route('projects.quickStore'), [
            'client_id' => $clientId, 'name' => 'Quick-form project',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $quick = Project::query()->where('name', 'Quick-form project')->firstOrFail();
        $this->assertNull($quick->workflow);
        $this->assertSame($workflowCount, DB::table('project_workflows')->count());
    }

    public function test_legacy_project_can_be_managed_and_financially_closed_without_a_workflow(): void
    {
        $legacy = Project::forceCreate([
            'project_number' => 'ADMIN-LEGACY', 'client_id' => $this->project->client_id,
            'name' => 'Legacy project', 'status' => 'on_hold', 'progress_percent' => 45,
            'stage' => 'setup', 'currency' => 'INR',
        ]);
        $this->get('/projects/'.$legacy->id)->assertOk()
            ->assertSee('Administrator controls')->assertDontSee('Workflow command centre');
        $endpoint = '/projects/'.$legacy->id.'/admin-state';
        $this->patch($endpoint, [
            'manual_status' => 'completed', 'manual_progress_percent' => 100,
            'reason' => 'Legacy execution was reviewed by the administrator.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->patch($endpoint, [
            'manual_status' => '', 'manual_progress_percent' => '',
            'reason' => 'Return the legacy project to its recorded state.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('on_hold', $legacy->fresh()->status);
        $this->assertSame(45, $legacy->fresh()->progress_percent);
        $this->assertNull($legacy->fresh()->workflow);

        $this->closeComplete(project: $legacy)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('closed', $legacy->fresh()->status);
        $closure = $legacy->financialClosures()->firstOrFail();
        $this->assertNull($closure->project_workflow_id);
        $this->assertSame([], $closure->financial_snapshot['open_operational_steps']);

        $migration = require database_path('migrations/2026_11_05_124000_make_project_closure_workflow_optional.php');
        $rollbackRejected = false;
        try {
            $migration->down();
        } catch (\RuntimeException $exception) {
            $rollbackRejected = true;
            $this->assertSame(
                'Workflow-independent closure records exist. Preserve them or reconcile before restoring the workflow requirement.',
                $exception->getMessage(),
            );
        }
        $this->assertTrue($rollbackRejected, 'The workflow requirement cannot be restored while workflow-free closure evidence exists.');
        $this->assertNull($legacy->financialClosures()->firstOrFail()->fresh()->project_workflow_id);
    }

    public function test_retired_qc_pending_status_does_not_complete_the_legacy_production_gate(): void
    {
        $this->product->forceFill([
            'status' => 'qc_pending', 'production_completed_quantity' => 10,
            'production_evidence' => 'Fictional completed production batch',
            'production_recorded_at' => now(),
        ])->save();
        $workflow = $this->project->workflow;
        $evaluations = app(ProjectOperationalReadiness::class)->evaluateAll($workflow);
        $production = collect($evaluations)->first(fn ($evaluation) =>
            $evaluation->project_product_id === $this->product->id
            && $evaluation->gate_key === ProjectOperationalReadiness::GATE_PRODUCTION
        );
        $this->assertNotNull($production);
        $this->assertSame('blocked', $production->result);
        $this->assertStringContainsString('Ready', $production->summary);

        $this->product->forceFill(['status' => 'ready'])->save();
        $evaluations = app(ProjectOperationalReadiness::class)->evaluateAll($workflow->fresh());
        $production = collect($evaluations)->first(fn ($evaluation) =>
            $evaluation->project_product_id === $this->product->id
            && $evaluation->gate_key === ProjectOperationalReadiness::GATE_PRODUCTION
        );
        $this->assertNotNull($production);
        $this->assertSame('passed', $production->result);
    }

    public function test_retired_product_workflow_status_survives_an_unrelated_edit_and_is_not_offered_in_the_editor(): void
    {
        $this->product->forceFill(['status' => 'qc_pending'])->save();
        $this->get('/projects/'.$this->project->id.'?tab=products')->assertOk()
            ->assertSee('Leave current status unchanged')->assertDontSee('QC Pending');

        $this->put(route('projects.products.update', $this->product), [
            'expected_ready_date' => '2026-12-01', 'actual_ready_date' => null,
            'production_completed_quantity' => 0, 'production_evidence' => null,
            'notes' => 'Updated unrelated project-owned note.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('qc_pending', $this->product->fresh()->status);
        $this->assertSame('Updated unrelated project-owned note.', $this->product->fresh()->notes);
    }

    public function test_internal_workflow_surfaces_are_unreachable_while_historical_records_remain_stored_and_hidden(): void
    {
        $workflow = $this->project->workflow;
        $step = $workflow->steps()->where('step_key', 'artwork_approved')->where('project_product_id', $this->product->id)->firstOrFail();
        $attachment = ProjectAttachment::create([
            'project_id' => $this->project->id, 'project_product_id' => $this->product->id,
            'category' => 'artwork', 'title' => 'Historical approval attachment',
            'file_path' => 'fixture/historical-artwork.pdf', 'original_name' => 'historical-artwork.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 10, 'extension' => 'pdf', 'uploaded_by' => $this->admin->id,
        ]);
        $approval = app(ProjectApprovals::class)->create(
            $workflow, $this->product->id, 'artwork', 'Historical artwork decision', null, null,
            $attachment, hash('sha256', 'historical-approval'), $this->admin->id
        );
        $qc = ProjectQualityInspection::create([
            'project_id' => $this->project->id, 'project_product_id' => $this->product->id,
            'inspected_quantity' => 1, 'passed_quantity' => 1, 'rejected_quantity' => 0, 'rework_quantity' => 0,
            'result' => 'passed', 'checklist' => ['workmanship' => true], 'notes' => 'PRIVATE-QC-HISTORY',
            'evidence_path' => 'fixture/historical-qc.pdf', 'evidence_original_name' => 'historical-qc.pdf',
            'evidence_mime' => 'application/pdf', 'evidence_size' => 10,
            'evidence_hash' => hash('sha256', 'qc-evidence'), 'content_hash' => hash('sha256', 'qc-record'),
            'inspected_by' => $this->admin->id, 'inspected_at' => now(),
        ]);
        $exception = ProjectException::create([
            'project_id' => $this->project->id, 'project_workflow_id' => $workflow->id,
            'project_workflow_step_id' => $step->id, 'project_product_id' => $this->product->id,
            'source_type' => 'workflow_step', 'source_key' => 'historical-workflow-step-'.$step->id,
            'source_fingerprint' => hash('sha256', 'exception-source'), 'category' => 'blocked',
            'severity' => 'warning', 'status' => 'open', 'title' => 'PRIVATE-EXCEPTION-HISTORY',
            'summary' => 'Historical exception data remains stored.', 'source_snapshot' => ['step_id' => $step->id],
            'detected_at' => now(),
        ]);
        foreach ([
            ['workflow_bypass', 'Workflow bypass recorded', 'PRIVATE-WORKFLOW-HISTORY'],
            ['approval_decision', 'Artwork approval decision', 'PRIVATE-APPROVAL-HISTORY'],
            ['quality_inspection_recorded', 'QC inspection recorded', 'PRIVATE-QC-LOG-HISTORY'],
            ['project_exception_detected', 'Project exception detected', 'PRIVATE-EXCEPTION-LOG-HISTORY'],
            ['project_activity', 'Project activity', 'PRIVATE-QC detail recorded during an unrelated event'],
        ] as [$event, $title, $description]) {
            ProjectLog::create([
                'project_id' => $this->project->id, 'user_id' => $this->admin->id,
                'actor_type' => 'internal', 'actor_name' => $this->admin->name,
                'event_type' => $event, 'title' => $title, 'description' => $description, 'is_public' => false,
            ]);
        }

        foreach ([
            'projects.workflow.start', 'projects.workflow.evaluate', 'projects.workflow.steps.update',
            'projects.workflow.steps.bypass', 'projects.workflow.gates.override', 'projects.approvals.store',
            'projects.approvals.override', 'projects.quality-inspections.store', 'projects.exceptions.index',
            'projects.work-queue.index', 'settings.workflow',
        ] as $retiredRoute) {
            $this->assertFalse(Route::has($retiredRoute), $retiredRoute.' must not expose an internal workflow action.');
        }
        $this->assertTrue(Route::has('client-portal.projects.approvals.decision'), 'The client-portal decision route remains available.');
        $this->assertDatabaseHas('project_workflow_steps', ['id' => $step->id]);
        $this->assertDatabaseHas('project_approval_requests', ['id' => $approval->id]);
        $this->assertDatabaseHas('project_quality_inspections', ['id' => $qc->id]);
        $this->assertDatabaseHas('project_exceptions', ['id' => $exception->id]);

        $this->get('/projects/'.$this->project->id.'?tab=workflow')->assertOk()
            ->assertSee('Administrator controls')->assertDontSee('Workflow command centre')
            ->assertDontSee('PRIVATE-EXCEPTION-HISTORY')->assertDontSee('PRIVATE-QC-HISTORY');
        $logs = $this->get('/projects/'.$this->project->id.'?tab=logs')->assertOk();
        foreach (['PRIVATE-WORKFLOW-HISTORY', 'PRIVATE-APPROVAL-HISTORY', 'PRIVATE-QC-LOG-HISTORY',
            'PRIVATE-EXCEPTION-LOG-HISTORY', 'PRIVATE-QC detail recorded'] as $privateDetail) {
            $logs->assertDontSee($privateDetail);
        }
    }

    public function test_schema_downgrade_refuses_to_erase_active_or_soft_deleted_decisions(): void
    {
        $this->state()->assertSessionHasNoErrors();
        $this->project->delete();
        $migration = require database_path('migrations/2026_11_01_100000_add_project_manual_state_overrides.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove project override columns');
        $migration->down();
    }

    public function test_client_portal_shows_published_progress_without_private_reasons_or_a_catalogue_product(): void
    {
        $this->state()->assertRedirect()->assertSessionHasNoErrors();
        $this->project->forceFill(['show_client_portal' => true])->save();
        $client = $this->project->client;
        $client->forceFill(['portal_enabled' => true])->save();
        $portalUser = ClientPortalUser::create([
            'client_id' => $client->id, 'username' => 'project-portal-fixture',
            'password' => bcrypt('fixture'), 'portal_enabled' => true, 'is_active' => true,
            'must_change_password' => false,
        ]);
        $this->withSession(['client_portal_user_id' => $portalUser->id]);
        $this->get('/client-portal/projects')->assertOk()->assertSee('73%')->assertSee('Set by office');
        $this->get('/client-portal/projects/'.$this->project->id)->assertOk()->assertSee('73%')
            ->assertSee('Carton')->assertDontSee('Administrator reviewed the current execution position.');
        $this->assertNull($this->product->product_id);
    }

    public function test_manual_state_service_rejects_invalid_values_without_the_http_validator(): void
    {
        $service = app(ProjectAdminState::class);
        foreach ([
            ['closed', 20, 'A clear and substantive reason.'], ['on_hold', 101, 'A clear and substantive reason.'],
            ['on_hold', -1, 'A clear and substantive reason.'], ['on_hold', 20, '            '],
        ] as [$status, $progress, $reason]) {
            try {
                $service->update($this->project, $this->admin, $status, $progress, $reason);
                $this->fail('The authoritative service must reject invalid state or a blank reason.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
        $this->assertSame('planned', $this->project->fresh()->status);
        $this->assertSame(0, $this->project->fresh()->progress_percent);
        $this->assertSame(0, $this->project->logs()->where('event_type', 'admin_state_changed')->count());
    }
}

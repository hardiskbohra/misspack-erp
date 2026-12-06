@if (auth()->user()?->canOverrideProjects())
    @php($projectIsClosed = in_array($project->status, \App\Models\Project::closureStatuses(), true))
    <section class="master-card master-card--flat project-detail-card project-admin-controls" id="project-admin-controls" aria-labelledby="project-admin-controls-title">
        <div class="master-section-head">
            <div>
                <h2 class="master-section-title" id="project-admin-controls-title">Administrator controls</h2>
                <p class="master-sub">Set project status and progress. This does not change invoices, payments, production quantities or shipment records.</p>
            </div>
        </div>
        <div class="project-admin-summary">
            <span>Published status: <strong>{{ $project->statusLabel() }}</strong>@if($project->manual_status !== null && ! $projectIsClosed) · Administrator-set @endif</span>
            @if ($projectIsClosed && $project->manual_status !== null)
                <span>Status override resumes after reopening: <strong>{{ \App\Models\Project::manualStatusOptions()[$project->manual_status] ?? $project->manual_status }}</strong></span>
            @endif
            <span>Published progress: <strong>{{ $progress }}%</strong>@if($project->manual_progress_percent !== null) · Administrator-set @endif</span>
        </div>

        @if (! $projectIsClosed)
            <form method="POST" action="{{ route('projects.admin-state', $project) }}" class="project-admin-state-form">
                @csrf
                @method('PATCH')
                <label class="master-field" for="project-admin-status">
                    <span class="master-label">Project status</span>
                    <select class="master-select" id="project-admin-status" name="manual_status">
                        <option value="" @selected(old('manual_status', $project->manual_status) === null)>Restore previous status</option>
                        @foreach (\App\Models\Project::manualStatusOptions() as $key => $label)
                            <option value="{{ $key }}" @selected(old('manual_status', $project->manual_status) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="master-field" for="project-admin-progress">
                    <span class="master-label">Progress percentage</span>
                    <input class="master-input" id="project-admin-progress" name="manual_progress_percent" type="number" min="0" max="100" step="1" value="{{ old('manual_progress_percent', $project->manual_progress_percent) }}" placeholder="Restore previous value">
                    <small class="master-help">Leave blank to restore the value from before the current administrator override. Zero is a valid value.</small>
                </label>
                <label class="master-field project-admin-reason" for="project-admin-reason">
                    <span class="master-label">Reason for this change</span>
                    <textarea class="master-textarea" id="project-admin-reason" name="reason" rows="2" minlength="10" maxlength="2000" required placeholder="Explain the updated project state">{{ old('reason') }}</textarea>
                </label>
                <button class="master-btn master-btn-primary" type="submit">Save administrator state</button>
            </form>
        @else
            <div class="master-alert warning" role="note">
                <i class="fa-solid fa-lock" aria-hidden="true"></i>
                <div><strong>Project is closed</strong><span>Reopen it in Financial closure before changing administrator-managed status or progress.</span></div>
            </div>
        @endif
        <p class="master-help">Status and progress are informational project fields only; they do not approve files, record production or settle balances. All changes require an audit reason.</p>
    </section>
@endif

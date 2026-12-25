@if (auth()->user()?->canOverrideProjects())
    @php($projectIsClosed = in_array($project->status, \App\Models\Project::closureStatuses(), true))
    <div class="master-modal project-admin-modal" id="project-admin-controls" role="dialog" aria-modal="true"
        aria-labelledby="project-admin-controls-title" aria-hidden="true"
        @if ($errors->has('manual_status') || $errors->has('manual_progress_percent') || $errors->has('reason')) data-open-on-errors="true" @endif>
        <div class="master-modal-card">
            @if (! $projectIsClosed)
                <form method="POST" action="{{ route('projects.admin-state', $project) }}" class="project-admin-state-form">
                    @csrf
                    @method('PATCH')
                    <div class="master-modal-header">
                        <div>
                            <h2 class="master-modal-title" id="project-admin-controls-title">Administrator controls</h2>
                            <p class="master-sub">{{ $project->statusLabel() }} · {{ $progress }}% complete</p>
                        </div>
                        <button type="button" class="master-modal-close" aria-label="Close administrator controls" data-close-modal>×</button>
                    </div>
                    <div class="master-modal-body project-admin-state-body">
                        <div class="master-modal-grid">
                            <label class="master-field" for="project-admin-status">
                                <span class="master-label">Status</span>
                                <select class="master-select" id="project-admin-status" name="manual_status">
                                    <option value="" @selected(old('manual_status', $project->manual_status) === null || old('manual_status', $project->manual_status) === '')>Restore previous status</option>
                                    @foreach (\App\Models\Project::manualStatusOptions() as $key => $label)
                                        <option value="{{ $key }}" @selected(old('manual_status', $project->manual_status) === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                                @error('manual_status')<span class="master-error" role="alert">{{ $message }}</span>@enderror
                            </label>
                            <label class="master-field" for="project-admin-progress">
                                <span class="master-label">Progress (%)</span>
                                <input class="master-input" id="project-admin-progress" name="manual_progress_percent"
                                    type="number" min="0" max="100" step="1"
                                    value="{{ old('manual_progress_percent', $project->manual_progress_percent) }}"
                                    placeholder="Restore previous value">
                                @error('manual_progress_percent')<span class="master-error" role="alert">{{ $message }}</span>@enderror
                            </label>
                        </div>
                        <label class="master-field project-admin-reason" for="project-admin-reason">
                            <span class="master-label">Reason</span>
                            <textarea class="master-textarea" id="project-admin-reason" name="reason" rows="2"
                                minlength="10" maxlength="2000" required placeholder="Briefly explain this change">{{ old('reason') }}</textarea>
                            @error('reason')<span class="master-error" role="alert">{{ $message }}</span>@enderror
                        </label>
                        <p class="master-help">Leave a field blank to restore its previous value. Changes are logged.</p>
                    </div>
                    <div class="master-modal-footer">
                        <button type="button" class="master-btn master-btn-light" data-close-modal>Cancel</button>
                        <button class="master-btn master-btn-primary" type="submit">Save changes</button>
                    </div>
                </form>
            @else
                <div class="master-modal-header">
                    <div>
                        <h2 class="master-modal-title" id="project-admin-controls-title">Administrator controls</h2>
                        <p class="master-sub">{{ $project->statusLabel() }} · {{ $progress }}% complete</p>
                    </div>
                    <button type="button" class="master-modal-close" aria-label="Close administrator controls" data-close-modal>×</button>
                </div>
                <div class="master-modal-body">
                    <p>This project is closed. Reopen it from Payments to change its status or progress.</p>
                    <a class="master-btn master-btn-soft" href="{{ $recordUrl('payments') }}">Open Payments</a>
                </div>
            @endif
        </div>
    </div>
@endif

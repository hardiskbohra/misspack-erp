<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\ProjectAdminState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ProjectAdminController extends Controller
{
    public function state(Request $request, Project $project, ProjectAdminState $state): RedirectResponse
    {
        abort_unless(Auth::user()?->canOverrideProjects(), 403);
        $data = $request->validate([
            'manual_status' => ['present', 'nullable', Rule::in(array_keys(Project::manualStatusOptions()))],
            'manual_progress_percent' => ['present', 'nullable', 'integer', 'min:0', 'max:100'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $state->update($project, Auth::user(), $data['manual_status'] ?: null,
            $data['manual_progress_percent'] === null ? null : (int) $data['manual_progress_percent'], trim($data['reason']));

        return back()->with('success', 'Administrator project status and progress saved.');
    }

}

<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\ProjectFinancialClosure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ProjectFinancialClosureController extends Controller
{
    public function close(Request $request, Project $project, ProjectFinancialClosure $closure): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'closure_confirmation' => ['accepted'],
        ]);
        $closure->close($project, (int) Auth::id(), false, trim($data['reason']));

        return back()->with('success', 'Project closed as financially complete. The signed source snapshot and decision reason are preserved.');
    }

    public function closeOutstanding(Request $request, Project $project, ProjectFinancialClosure $closure): RedirectResponse
    {
        abort_unless(Auth::user()?->canOverrideProjects(), 403);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:20', 'max:2000'],
            'risk_acknowledgement' => ['accepted'],
            'expected_resolution_date' => ['required', 'date', 'after_or_equal:today'],
        ]);
        $closure->close($project, (int) Auth::id(), true, trim($data['reason']), $data['expected_resolution_date']);

        return back()->with('warning', 'Manager decision recorded. The project is closed with outstanding financials; every underlying balance remains active.');
    }

    public function reopen(Request $request, Project $project, ProjectFinancialClosure $closure): RedirectResponse
    {
        abort_unless(Auth::user()?->canOverrideProjects(), 403);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'reopen_confirmation' => ['accepted'],
        ]);
        $closure->reopen($project, (int) Auth::id(), trim($data['reason']));

        return back()->with('success', 'Project reopened. Previous closure decisions remain in immutable history.');
    }
}

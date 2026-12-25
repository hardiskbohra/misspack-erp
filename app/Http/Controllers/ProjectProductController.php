<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\ProjectLog;
use App\Models\ProjectProduct;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProjectProductController extends Controller
{
    /**
     * The office edits what the project owns, and only that.
     *
     * A project product is created by the invoice or purchase document that
     * mentions it — `App\Services\ProjectProducts` is the one writer of the
     * product, the quantity, the rate, the currency, the vendor and the
     * supplier's document number — and there is no add door and no delete door
     * on the tab. What is left here is the project's own half of the row: where
     * the product stands, when it is expected and when it was ready, and the
     * notes the office keeps about it. A request that tries to post the
     * document's fields is not validated, so a crafted form cannot overwrite
     * the facts an invoice owns.
     */
    public function update(Request $request, ProjectProduct $projectProduct): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(ProjectProduct::internalStatusOptions()))],
            'expected_ready_date' => ['nullable', 'date'],
            'actual_ready_date' => ['nullable', 'date'],
            'production_completed_quantity' => ['required', 'numeric', 'min:0', 'max:'.$projectProduct->quantity],
            'production_evidence' => [Rule::requiredIf(fn () => (float) $request->input('production_completed_quantity') > 0), 'nullable', 'string', 'max:4000'],
            'notes' => ['nullable', 'string'],
        ]);

        if (($data['status'] ?? null) === null) {
            unset($data['status']);
        }

        DB::transaction(function () use ($projectProduct, $data) {
            $project = Project::query()->whereKey($projectProduct->project_id)->lockForUpdate()->firstOrFail();
            $projectProduct = ProjectProduct::query()->whereKey($projectProduct->id)->lockForUpdate()->firstOrFail();
            if ((int) $projectProduct->project_id !== (int) $project->id || (float) $data['production_completed_quantity'] > (float) $projectProduct->quantity) {
                throw ValidationException::withMessages(['production_completed_quantity' => 'The product or quantity changed. Reload before saving.']);
            }
            $old = $projectProduct->toArray();
            if ((float) $projectProduct->production_completed_quantity !== (float) $data['production_completed_quantity']
                || (string) $projectProduct->production_evidence !== (string) ($data['production_evidence'] ?? '')) {
                $data['production_recorded_by'] = Auth::id();
                $data['production_recorded_at'] = now();
            }
            $projectProduct->update($data);
            $this->writeLog($project, 'product_updated', 'Product updated', $projectProduct->product_name.' details were updated.', ['old' => $old, 'new' => $projectProduct->fresh()->toArray()], $projectProduct->id);
        });

        return back()->with('success', 'Project product updated successfully.');
    }

    private function writeLog(Project $project, string $eventType, string $title, ?string $description = null, ?array $newValues = null, ?int $projectProductId = null): void
    {
        ProjectLog::create([
            'project_id' => $project->id,
            'project_product_id' => $projectProductId,
            'user_id' => Auth::id(),
            'actor_type' => 'internal',
            'actor_name' => Auth::user()->name ?? 'Internal Team',
            'event_type' => $eventType,
            'title' => $title,
            'description' => $description,
            'new_values' => $newValues,
            'is_public' => false,
        ]);
    }
}

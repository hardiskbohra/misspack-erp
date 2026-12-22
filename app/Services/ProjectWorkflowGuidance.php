<?php

namespace App\Services;

use App\Models\ProjectWorkflowStep;
use App\Models\Shipment;
use Illuminate\Support\Facades\Route;

/**
 * Turns an internal gate key into a plain-language next action.
 *
 * The coordinator should not need to know which ERP module owns a source fact.
 * Recipes link to the current project or operational records; legacy workflow
 * history remains advisory and is not an internal action surface.
 */
class ProjectWorkflowGuidance
{
    public function forStep(ProjectWorkflowStep $step): array
    {
        $step->loadMissing('workflow.project', 'product');
        $project = $step->workflow->project;
        $product = $step->product;
        $projectRecord = route('projects.show', $project);
        $projectProducts = route('projects.show', ['project' => $project, 'tab' => 'products']);
        $commercial = route('projects.show', ['project' => $project, 'tab' => 'invoices']);
        $context = ['project_id' => $project->id, 'return_to' => $projectRecord];
        $planningShipment = in_array($step->step_key, ['dispatch_approved', 'shipment_dispatched'], true)
            ? $project->shipments()->where('status', Shipment::STATUS_PLANNING)->latest('id')->first()
            : null;
        $dispatchShipment = $planningShipment;
        $staleDispatchSnapshot = false;
        if ($step->step_key === ShipmentDispatchAuthorization::GATE_KEY) {
            // A project has one current dispatch gate, whose evidence may
            // belong to a shipment that has already left Planning.
            $current = $step->workflow->evaluations()->whereNull('project_product_id')
                ->where('gate_key', ShipmentDispatchAuthorization::GATE_KEY)->latest('evaluated_at')->latest('id')->first();
            $shipmentId = (int) data_get($current?->details, 'shipment_id', 0);
            if ($shipmentId > 0) {
                $dispatchShipment = $project->shipments()->whereKey($shipmentId)
                    ->whereIn('status', array_merge([Shipment::STATUS_PLANNING], Shipment::dispatchedStatuses()))->first();
                $staleDispatchSnapshot = ! $dispatchShipment;
            }
        }
        if ($staleDispatchSnapshot) {
            return $this->recipe(
                'Review the previous dispatch check',
                'This check refers to a shipment that is no longer active in this project. It has not been reassigned to another shipment.',
                'Open project shipments', route('projects.show', ['project' => $project, 'tab' => 'shipments']),
                ['Review the shipment referenced by the check.', 'Use the readiness warning on an active shipment to identify advisory evidence gaps.', 'Correct product identity or quantity errors on the active shipment itself.'],
                'Shipment', false, 'shipments'
            );
        }

        return match ($step->step_key) {
            'project_setup' => $this->recipe(
                'Review project setup',
                'Confirm the project coordinator, dates, client and execution scope on the project record.',
                'Edit project', route('projects.edit', $project),
                ['Confirm the project coordinator.', 'Check target dates and scope.', 'Save any required project-record changes.'],
                'Project record', false, 'overview'
            ),
            'commercial_baseline' => $this->recipe(
                'Review the project Proforma Invoice',
                'Use the project invoice list to confirm the current commercial document and its terms.',
                'Open project invoices', $commercial,
                ['Confirm which Proforma applies to this project.', 'Review its advance and balance-before-dispatch terms.', 'Update the invoice record if its source facts are out of date.'],
                'Sales invoice', false, 'invoices'
            ),
            'advance_received' => $this->recipe(
                'Record and allocate the client advance',
                'Post the inward receipt and allocate it to this project or its Proforma. The payment status is calculated from the ledger—not from a checkbox.',
                'Record receipt', $commercial,
                ['Record the client receipt against the relevant invoice or project.', 'The ledger entry remains the source of truth for the balance.', 'Review the updated payment and invoice records after saving.'],
                'Invoice receipt', false, 'commercial', 'receipt'
            ),
            'procurement_ready' => $this->recipe(
                'Create the vendor Purchase Order',
                'Assign the vendor through a project-linked Purchase Order and cover the required product quantity.',
                'Create Purchase Order', route('purchase-invoices.create', ['type' => 'order', 'project_product_id' => $product?->id] + $context),
                ['Choose the supplying vendor.', 'Keep this project selected.', 'Add the product quantity and save or approve the order.'],
                'Purchase order', false, 'products'
            ),
            'artwork_approved' => $this->recipe(
                'Review historical artwork evidence',
                'Client approval records remain available to the client portal, but internal approval actions are retired. Review the product record and current client-facing documents.',
                'Open project products', $projectProducts,
                ['Confirm that the product record is current.', 'Use the client portal for any active client decision.', 'Do not treat this historical control as a shipment blocker.'],
                'Product and client records', false, 'products'
            ),
            'pps_approved' => $this->recipe(
                'Review historical PPS evidence',
                'Client decision history remains available in the client portal, but internal PPS approval actions are retired. Review the product record and current source documents.',
                'Open project products', $projectProducts,
                ['Confirm that the product record is current.', 'Use the client portal for any active client decision.', 'Do not treat this historical control as a shipment blocker.'],
                'Product and client records', false, 'products'
            ),
            'production_complete' => $this->recipe(
                'Record completed production quantity',
                'Enter the quantity actually completed and the production evidence. Partial completion remains visible and the remaining quantity stays open.',
                'Record production', $projectProducts,
                ['Enter completed quantity and production evidence.', 'Keep In Production for a partial quantity.', 'Mark the product Ready only after full quantity and evidence are recorded.'],
                'Production record', false, 'products', 'production'
            ),
            'quality_passed' => $this->recipe(
                'Review historical quality evidence',
                'Internal QC entry and history screens are retired. Existing inspection data remains preserved and can continue to inform advisory shipment readiness.',
                'Open project products', $projectProducts,
                ['Review the current product record.', 'Use the shipment readiness warning to identify a missing inspection.', 'Do not treat this historical control as an identity or quantity blocker.'],
                'Quality history', false, 'products'
            ),
            'packing_verified' => $this->recipe(
                'Create and confirm the Packaging List',
                'Pack the project quantities and mark the list Confirmed. Workflow checks the current carton and item details automatically.',
                'Open Packaging Lists', route('packaging-lists.index', ['search' => $project->project_number]),
                ['Generate or create a list for this project.', 'Allocate items into carton groups.', 'Resolve any automatic check issues and mark the list Confirmed.'],
                'Packaging List', true, 'products'
            ),
            'dispatch_balance' => $this->recipe(
                'Record the complete pre-dispatch balance',
                'Allocate inward receipts until the required balance is covered. Shipment tracking may proceed with a warning; the payment remains due.',
                'Record receipt', $commercial,
                ['Record the receipt against the relevant invoice or project.', 'The ledger entry is linked to this project automatically.', 'Review the current invoice balance after saving.'],
                'Invoice receipt', false, 'commercial', 'receipt'
            ),
            'dispatch_approved', 'shipment_dispatched' => $dispatchShipment
                ? $this->recipe(
                    'Review dispatch readiness for '.$dispatchShipment->shipment_number,
                    'Confirmed packing, quality, client-approval and document checks remain advisory. Any product lines present still need valid project-product identity and positive quantities for first dispatch; an empty product list remains a readiness warning, not a status blocker.',
                    'Open shipment', route('shipments.show', $dispatchShipment),
                    ['Review the shipment readiness warning.', 'Confirm the linked Packaging List and project documents.', 'Correct any product identity or quantity error before the first dispatch.'],
                    'Shipment readiness', false, 'shipments'
                ) + ['shipment_id' => $dispatchShipment->id]
                : $this->recipe(
                    'Create the next partial shipment in Planning',
                    'Create a Planning shipment for the quantity being dispatched. Partial shipments may use one confirmed Packaging List at a time.',
                    'Create shipment', route('shipments.create', $context),
                    ['Create the project shipment in Planning.', 'Set quantities for this partial dispatch.', 'Link a confirmed Packaging List and review any readiness warning.'],
                    'Shipment', false, 'products'
                ),
            'delivery_complete', 'delivery_reconciled' => $this->recipe(
                'Record the delivery receipt',
                'Open the project shipment and record accepted, short, damaged, rejected or returned quantities with POD evidence.',
                'Open project shipments', route('projects.show', ['project' => $project, 'tab' => 'shipments']),
                ['Open the delivered shipment.', 'Record the line-level delivery receipt.', 'Attach POD evidence and reconcile discrepancies.'],
                'Delivery receipt', false, 'products'
            ),
            ProjectFinancialClosure::GATE => $this->recipe(
                'Review commercial closure',
                'Reconcile receivables, payables, advances and unapplied cash on the project record, then choose ordinary or outstanding-balance closure.',
                'Review closure', $projectRecord,
                ['Review every financial category.', 'Resolve source balances or document accepted risk.', 'Record the closure decision.'],
                'Financial closure', false, 'commercial'
            ),
            ProjectFeedbackClosure::GATE => $this->recipe(
                'Close the client feedback loop',
                'Collect the close-out response and resolve every required feedback action before final closure.',
                'Open feedback', route('projects.show', ['project' => $project, 'tab' => 'feedback']),
                ['Check the close-out request state.', 'Send a reminder when due.', 'Resolve all feedback follow-up actions.'],
                'Feedback', false, 'commercial'
            ),
            default => $this->recipe(
                'Review the current source record',
                $step->blocked_reason ?: 'Review the current source facts on the project record.',
                'Open project', $projectRecord,
                ['Review the source-controlled reason.', 'Update the relevant business record if needed.', 'Use the project or shipment record as the source of truth.'],
                'Project record', false, 'overview'
            ),
        };
    }

    private function recipe(string $title, string $instruction, string $label, string $url, array $checklist, string $source, bool $newTab, string $view, ?string $modal = null): array
    {
        return compact('title', 'instruction', 'label', 'url', 'checklist', 'source', 'newTab', 'view', 'modal');
    }
}

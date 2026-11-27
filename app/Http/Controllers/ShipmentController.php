<?php

namespace App\Http\Controllers;

use App\Events\ShipmentStatusChanged;
use App\Models\CashflowAccount;
use App\Models\CashflowEntry;
use App\Models\SalesInvoice;
use App\Models\SavedView;
use App\Models\Project;
use App\Models\ProjectProduct;
use App\Models\ProjectWorkflow;
use App\Helpers\CommonHelper;
use App\Helpers\DateRanges;
use App\Models\Shipment;
use App\Models\ShipmentAttachment;
use App\Models\ShipmentCost;
use App\Models\ShipmentItem;
use App\Models\ShipmentTrackingHistory;
use App\Services\ClientPortalNotifier;
use App\Services\SavedViews;
use App\Services\ShipmentCostCashflowSync;
use App\Services\ShipmentCostLedger;
use App\Services\ShipmentCommentFiles;
use App\Services\ShipmentDocuments;
use App\Services\ShipmentDispatchAuthorization;
use App\Services\ShipmentPartyDirectory;
use App\Services\ProjectWorkflowGates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShipmentController extends Controller
{
    /** Ceiling for the bulk sticker sheet — a 60-sticker run is already 8 A4 pages. */
    private const STICKER_SHEET_LIMIT = 60;

    private const SHOW_TABS = [
        'overview' => 'Overview',
        'tracking' => 'Tracking',
        'products' => 'Products & delivery',
        'costs' => 'Costs',
        'documents' => 'Documents',
        'comments' => 'Comments',
    ];

    public function index(Request $request): View
    {
        // Jumping back into a saved view simply re-runs its filters.
        if ($savedQuery = $this->resolveSavedView($request)) {
            return redirect()->route('shipments.index', $savedQuery);
        }

        $search = $request->query('search');
        $status = $request->query('status', 'all');
        $type = $request->query('type', 'all');
        $currency = $request->query('currency', 'all');
        /* Dates or nothing, through the module's own date reader: a filter that
           names a range where a day belongs widens the list instead of throwing
           a 500 at the operator. */
        $fromDate = DateRanges::normalise($request->query('from_date'));
        $toDate = DateRanges::normalise($request->query('to_date'));
        $attention = $request->query('attention');

        // Open shipments first, finished ones below; date is the tie-breaker
        // inside each group (see Shipment::scopePriorityOrder).
        $shipments = $this->filteredQuery($request)
            ->with(['creator', 'latestPackagingList', 'latestDeliveryReceipt'])
            ->withCount('items')
            ->withCount('costs')
            ->withSum(['costs as cost_same_currency' => fn ($query) => $query->whereColumn('shipment_costs.currency', 'shipments.currency')], 'amount')
            ->withSum('costs as cost_inr_total', 'amount_in_inr')
            ->priorityOrder()
            ->paginate(50)
            ->withQueryString();

        $ledger = app(ShipmentCostLedger::class);

        // Total spent "as per the shown entries": everything matching the
        // current filters (not just this page), in rupees. Every cost head
        // already carries the rupee value it was booked at, so the total is the
        // sum of those numbers — rates are never re-applied or averaged.
        $spendInr = $this->spendInr($request);
        $spendEntries = $this->filteredQuery($request)
            ->where(function ($query) {
                $query->whereHas('costs')
                    ->orWhere(fn ($legacy) => $legacy->whereNotNull('shipment_cost')->whereDoesntHave('costs'));
            })
            ->count();

        // And the same total for the rows actually on screen, for the footer.
        $pageSpendInr = 0.0;
        foreach ($shipments->getCollection() as $shipment) {
            if ((int) $shipment->costs_count > 0) {
                $pageSpendInr += (float) $ledger->totals($shipment)['inr'];

                continue;
            }

            if ($shipment->shipment_cost !== null && strtoupper((string) ($shipment->currency ?: 'INR')) === 'INR') {
                $pageSpendInr += (float) $shipment->shipment_cost;
            }
        }
        $pageSpendInr = round($pageSpendInr, 2);

        $stats = [
            'total' => Shipment::count(),
            'domestic' => Shipment::where('shipment_type', Shipment::TYPE_DOMESTIC)->count(),
            'import' => Shipment::where('shipment_type', Shipment::TYPE_IMPORT)->count(),
            'in_transit' => Shipment::where('status', Shipment::STATUS_IN_TRANSIT)->count(),
            'custom_hold' => Shipment::where('status', Shipment::STATUS_CUSTOM_HOLD)->count(),
            'delayed' => Shipment::where('status', Shipment::STATUS_DELAYED)->count(),
            'out_for_delivery' => Shipment::where('status', Shipment::STATUS_OUT_DELIVERY)->count(),
            'delivered' => Shipment::where('status', Shipment::STATUS_DELIVERED)->count(),
        ];

        $savedViews = app(SavedViews::class);

        // Validation may return to a filtered page that no longer contains the
        // submitted shipment. Reopen that exact record, not a different row.
        $statusModalShipment = null;
        $oldShipmentId = $request->session()->getOldInput('_list_shipment_id');
        if ($request->session()->has('errors') && $request->session()->getOldInput('_list_status_modal') === '1'
            && $request->user()->hasPermission('operations.manage') && is_scalar($oldShipmentId) && ctype_digit((string) $oldShipmentId)) {
            $statusModalShipment = Shipment::find((int) $oldShipmentId);
        }

        return view('shipments.index', [
            'shipments' => $shipments,
            'stats' => $stats,
            'spendInr' => $spendInr,
            'spendEntries' => $spendEntries,
            'pageSpendInr' => $pageSpendInr,
            'partyFields' => ShipmentPartyDirectory::PARTIES,
            'partyNames' => $this->partyNames(),
            'attention' => $attention,
            'attentionCounts' => $this->attentionCounts($request),
            'savedViews' => $savedViews->forUser(Auth::id(), 'shipments'),
            'statusModalShipment' => $statusModalShipment,
            'documentTypes' => ShipmentDocuments::labels(),
            'search' => $search,
            'status' => $status,
            'type' => $type,
            'currency' => $currency,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
            'statusOptions' => Shipment::statusOptions(),
            'typeOptions' => Shipment::typeOptions(),
            'currencyOptions' => Shipment::currencyOptions(),
            'costBorneByOptions' => Shipment::costBorneByOptions(),
            'modeOptions' => Shipment::modeOptions(),
        ]);
    }

    public function create(Request $request): View
    {
        $project = Project::query()->find((int) $request->query('project_id'));
        $shipment = new Shipment([
            'shipment_number' => $this->makeShipmentNumber(),
            'shipment_type' => Shipment::TYPE_DOMESTIC,
            'shipment_mode' => 'courier',
            'pickup_date' => now()->toDateString(),
            'status' => Shipment::STATUS_PLANNING,
            'currency' => $project?->currency ?: 'INR',
            'cost_borne_by' => 'misspack',
            'project_id' => $project?->id,
            'client_id' => $project?->client_id,
        ]);
        $shipment->setRelation('items', $project
            ? $this->projectShipmentItemDefaults($project)->map(fn (array $row) => new ShipmentItem($row))
            : collect());
        $shipment->setRelation('attachments', collect());

        return view('shipments.form', $this->formData($shipment));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $this->validatePhotoAttachments($request);
        $items = $data['items'] ?? [];
        unset($data['items'], $data['attachment_photos'], $data['notify_client'], $data['document_type']);

        /* a shipment can be created already delivered: same rule, same default */
        $data = Shipment::withDeliveryDefaults($data);
        $this->assertDeliveryDateAllowed($data['drop_date'] ?? null, $data['pickup_date'] ?? null);
        if (! empty($data['project_id']) && in_array($data['status'], Shipment::dispatchedStatuses(), true)) {
            throw ValidationException::withMessages(['status' => 'Save the project shipment in Planning first, then update its status. Outstanding readiness checks will be shown as warnings.']);
        }
        $probe = new Shipment(['status' => Shipment::STATUS_PLANNING, 'project_id' => $data['project_id'] ?? null]);
        $this->assertStatusChangeAllowed($probe, $data['status'], ['remarks' => $data['delay_reason'] ?? $data['notes'] ?? null]);

        $shipment = DB::transaction(function () use ($request, $data, $items) {
            // Planning lines are reservations used by dispatch quantity checks.
            // Serialize their creation with status changes for this project.
            $this->lockShipmentProjects([$data['project_id'] ?? null]);
            app(\App\Services\SalesInvoiceLinkGuard::class)->lockInvoices([$data['sales_invoice_id'] ?? null]);
            $data['shipment_number'] = $data['shipment_number'] ?: $this->makeShipmentNumber();
            $data['show_client_portal'] = $request->boolean('show_client_portal');
            $data['public_token'] = Str::random(48);
            $data['created_by'] = Auth::id();

            $shipment = Shipment::create($data);
            $this->syncItems($shipment, $items);
            $this->storePhotoAttachments($request, $shipment);
            $this->addHistory($shipment, $shipment->status, 'Shipment created', $shipment->from_city ?: $shipment->from_country);

            return $shipment;
        });

        $this->refreshProjectReadiness($shipment);

        $returnTo = app(\App\Services\ProjectWorkflowReturn::class)->from($request);
        return $returnTo
            ? redirect()->to($returnTo)->with('success', 'Shipment saved. Workflow sources were recalculated.')
            : redirect()
                ->route('shipments.show', $shipment)
                ->with('success', 'Shipment created successfully. Create its packaging list from the Packaging Lists module when packing details are ready.');
    }

    public function quickStore(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'identity_name' => ['required', 'string', 'max:255'],
            'shipment_type' => ['required', 'in:domestic,import,export'],
            'pickup_date' => ['nullable', 'date'],
            'drop_date' => ['nullable', 'date', 'after_or_equal:pickup_date'],
            'from_name' => ['nullable', 'string', 'max:255'],
            'to_name' => ['nullable', 'string', 'max:255'],
            'logistic_partner' => ['nullable', 'string', 'max:255'],
            'tracking_number' => ['nullable', 'string', 'max:255'],
            'bill_of_entry_number' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:planning,picked_up,in_transit,custom_hold,delayed,out_for_delivery,delivered,cancelled'],
            'shipment_cost' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'in:INR,RMB,USD'],
            'cost_borne_by' => ['nullable', 'in:shipper,receiver,misspack'],
            'notes' => ['nullable', 'string'],
        ]);

        $shipment = DB::transaction(function () use ($data) {
            $data['shipment_number'] = $this->makeShipmentNumber();
            $data['shipment_mode'] = 'courier';
            $data['status'] = 'planning';
            $data['currency'] = 'INR';
            $data['public_token'] = Str::random(48);
            $data['created_by'] = Auth::id();

            $shipment = Shipment::create($data);
            $this->addHistory($shipment, $shipment->status, 'Quick shipment created', null);

            return $shipment;
        });

        return redirect()
            ->route('shipments.show', $shipment)
            ->with('success', 'Quick shipment created successfully. Create its packaging list from the Packaging Lists module when needed.');
    }

    public function show(Request $request, Shipment $shipment): View
    {
        $requestedTab = $request->query('tab');
        $tab = is_string($requestedTab) && array_key_exists($requestedTab, self::SHOW_TABS) ? $requestedTab : 'overview';
        // Preserve existing entry points from the shipment/project lists and
        // reopen the same receipt sheet after a failed submission.
        if ($request->boolean('record_delivery_receipt') || old('delivery_receipt_form')) $tab = 'products';
        if (old('shipment_comment_form')) $tab = 'comments';

        $shipment->load([
            'items.packingAllocations.packagingListItem.carton.packagingList', 'items.deliveryReceiptLines', 'deliveryReceipts.lines.shipmentItem', 'deliveryReceipts.recorder', 'histories', 'attachments', 'client', 'project', 'salesInvoice', 'latestPackagingList',
            'costs.vendor', 'costs.paidAccount',
        ]);
        $commentsAvailable = Schema::hasTable('shipment_comments') && Schema::hasTable('shipment_comment_attachments');
        $commentCount = $commentsAvailable ? $shipment->comments()->count() : 0;
        if ($commentsAvailable && $tab === 'comments') $shipment->load(['comments.creator', 'comments.attachments']);

        return view('shipments.show', array_merge($this->formData($shipment), [
            'tabs' => self::SHOW_TABS,
            'tab' => $tab,
            'commentsAvailable' => $commentsAvailable,
            'tabCounts' => [
                'tracking' => $shipment->histories->count(),
                'products' => $shipment->items->count(),
                'costs' => $shipment->costs->count(),
                'documents' => $shipment->attachments->count(),
                'comments' => $commentCount,
            ],
        ]));
    }

    public function edit(Shipment $shipment): View
    {
        $shipment->load(['items.packingAllocations.packagingListItem.carton.packagingList', 'histories.creator', 'attachments.uploader']);

        return view('shipments.form', $this->formData($shipment));
    }

    public function update(Request $request, Shipment $shipment): RedirectResponse
    {
        // A missing collection is not the same as an operator clearing every
        // row. The editable form sends a marker even when it has no rows.
        $replaceItems = $request->has('items') || $request->boolean('items_present');
        $data = $this->validatedData($request, $shipment);
        $this->validatePhotoAttachments($request);
        $items = $data['items'] ?? [];
        unset($data['items'], $data['attachment_photos'], $data['notify_client'], $data['document_type']);

        /* Marking it delivered without a date records today rather than
           refusing the change, so the operator is never blocked by it. */
        $data = Shipment::withDeliveryDefaults($data, $shipment);

        $this->assertDeliveryDateAllowed(
            $data['drop_date'] ?? null,
            $data['pickup_date'] ?? optional($shipment->pickup_date)->toDateString()
        );

        $this->assertStatusChangeAllowed($shipment, $data['status'], [
            'remarks' => $request->input('delay_reason') ?: $request->input('remarks'),
        ]);

        $readinessTransition = $shipment->status !== $data['status']
            && in_array($data['status'], Shipment::dispatchedStatuses(), true);
        $dispatchTransition = $shipment->status === Shipment::STATUS_PLANNING && $readinessTransition;
        $authorizationCandidate = clone $shipment;
        $authorizationCandidate->status = $data['status'];
        if (array_key_exists('project_id', $data)) {
            $authorizationCandidate->project_id = $data['project_id'];
            $authorizationCandidate->unsetRelation('project');
        }
        // If the project is changed in this same edit, its own evidence and
        // financial facts apply, not the previous project's cached relation.
        $workflow = $authorizationCandidate->project?->workflow;
        $oldStatus = $shipment->status;
        $oldProjectId = (int) $shipment->project_id;
        $targetProjectId = (int) (array_key_exists('project_id', $data) ? $data['project_id'] : $oldProjectId);
        $balanceWarning = null;
        $readinessWarning = null;

        $authorizationError = DB::transaction(function () use ($request, $shipment, $data, $items, $replaceItems, $oldStatus, $oldProjectId, $targetProjectId, $dispatchTransition, $readinessTransition, $workflow, &$balanceWarning, &$readinessWarning) {
            // Lock both projects in deterministic order when a shipment is
            // reassigned, even if neither currently has a workflow.
            $projects = $this->lockShipmentProjects([$oldProjectId, $targetProjectId]);
            app(\App\Services\SalesInvoiceLinkGuard::class)->lockInvoices([$data['sales_invoice_id'] ?? null]);
            $current = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== $oldStatus || (int) $current->project_id !== $oldProjectId) {
                throw ValidationException::withMessages(['status' => 'The shipment status or project changed. Refresh the shipment before saving again.']);
            }
            $shipment->setRawAttributes($current->getAttributes(), true);
            if ($readinessTransition) {
                $currentWorkflow = $targetProjectId && $projects->has($targetProjectId)
                    ? ProjectWorkflow::query()->where('project_id', $targetProjectId)->lockForUpdate()->first() : null;
                if ((int) ($currentWorkflow?->id ?? 0) !== (int) ($workflow?->id ?? 0)) {
                    throw ValidationException::withMessages(['status' => 'The project workflow changed. Refresh the shipment before saving again.']);
                }
                $workflow = $currentWorkflow;
            }
            $data['show_client_portal'] = $request->boolean('show_client_portal');
            if ($dispatchTransition && $workflow) {
                $authorization = app(ShipmentDispatchAuthorization::class);
                $candidate = clone $shipment;
                $candidate->fill($data);
                $candidate->unsetRelation('project');
                // Match syncItems' defaults while inspecting the proposed rows;
                // no shipment or line changes are written if a real control fails.
                $rows = $replaceItems
                    ? array_map(fn ($item) => array_merge($item, ['quantity' => $item['quantity'] ?? 1, 'unit' => $item['unit'] ?? 'pcs']), $items)
                    : $authorization->rowsFromShipment($shipment, true);
                $lockedAssessment = $authorization->evaluateForTracking($candidate, $workflow, $rows, Auth::id(), true);
                try {
                    $this->assertTrackingAuthorization($lockedAssessment);
                } catch (ValidationException $error) {
                    // Commit the factual failed check so a manager can review
                    // the risk, without saving the proposed shipment edit.
                    return $error;
                }
                $readinessWarning = $this->dispatchReadinessWarning($candidate, $lockedAssessment);
                $balanceWarning = $this->dispatchBalanceWarning($candidate, $workflow);
            }
            $shipment->update($data);
            if ($oldStatus === Shipment::STATUS_PLANNING && $replaceItems) {
                $this->syncItems($shipment, $items);
            }
            if ($readinessTransition && ! $dispatchTransition && $workflow) {
                $readinessWarning = $this->laterDispatchReadinessWarning($shipment, $workflow);
            }
            $this->storePhotoAttachments($request, $shipment, $request->boolean('is_public'));

            if ($oldStatus !== $shipment->status) {
                $this->addHistory($shipment, $shipment->status, 'Status changed from '.Shipment::statusOptions()[$oldStatus].' to '.$shipment->statusLabel(), null);
                $this->notifyClientOfStatus($shipment, $oldStatus, $request->boolean('notify_client', true));
            }

            return null;
        });
        if ($authorizationError) throw $authorizationError;

        if ($oldStatus !== $shipment->status) {
            ShipmentStatusChanged::dispatch($shipment->fresh(), $oldStatus);
        }
        $this->refreshProjectReadiness($shipment->fresh());

        $redirect = redirect()
            ->route('shipments.show', $shipment)
            ->with('success', 'Shipment updated successfully.');

        // Soft paperwork gate: a delivery may still go through, but the office
        // is told exactly which mandatory documents are missing for the file.
        if ($shipment->status === Shipment::STATUS_DELIVERED) {
            $paperwork = app(ShipmentDocuments::class)->summary($shipment);

            if (! $paperwork['complete']) {
                $redirect->with(
                    'warning',
                    'Marked delivered, but paperwork is incomplete — missing '.implode(', ', $paperwork['missing']).'.'
                );
            }
        }

        return $this->withReadinessWarning($this->withBalanceWarning($redirect, $balanceWarning), $readinessWarning);
    }

    public function destroy(Shipment $shipment): RedirectResponse
    {
        $publicFiles = [];
        $privateFiles = [];
        $project = null;
        DB::transaction(function () use ($shipment, &$project, &$publicFiles, &$privateFiles) {
            // Match comment writes: hold the parent before reading its files or
            // deleting it, and do not remove any files if the DB delete fails.
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            abort_if(in_array($locked->status, Shipment::dispatchedStatuses(), true), 422, 'A dispatched shipment is an operational audit record. Cancel it before deletion.');
            abort_if($locked->deliveryReceipts()->exists(), 422, 'A shipment with immutable delivery receipts cannot be deleted.');
            $project = $locked->project;
            $publicFiles = $locked->attachments()->lockForUpdate()->pluck('file_path')->filter()->all();
            if (Schema::hasTable('shipment_comments') && Schema::hasTable('shipment_comment_attachments')) {
                $privateFiles = DB::table('shipment_comment_attachments as files')
                    ->join('shipment_comments as comments', 'comments.id', '=', 'files.shipment_comment_id')
                    ->where('comments.shipment_id', $locked->id)->lockForUpdate()->pluck('files.file_path')->all();
            }
            $locked->delete();
        });
        if ($publicFiles) Storage::disk('public')->delete($publicFiles);
        $removed = app(ShipmentCommentFiles::class)->remove($privateFiles);
        if ($project?->workflow) {
            app(\App\Services\ProjectOperationalReadiness::class)->evaluateAll($project->workflow, Auth::id());
        }

        return redirect()->route('shipments.index')->with($removed ? 'success' : 'warning', $removed
            ? 'Shipment deleted successfully.'
            : 'Shipment deleted, but some private comment files could not be removed. Please contact an administrator.');
    }

    public function storeHistory(Request $request, Shipment $shipment): RedirectResponse
    {
        $expectedStatus = null;
        if ($request->input('_list_status_modal') === '1') {
            // The route-bound record, not an editable hidden field, determines
            // which shipment is reopened when validation returns to the list.
            $request->merge(['_list_shipment_id' => (string) $shipment->getKey()]);
            $expectedStatus = $request->validate([
                // A legacy status may no longer be in the current options;
                // it still serves as a valid comparison token.
                '_expected_status' => ['required', 'string', 'max:30'],
            ])['_expected_status'];
            $this->assertListStatusCurrent($shipment, $expectedStatus);
        }

        $data = $this->validatedHistoryData($request);

        /* The delivery date belongs to the shipment, not to the history row, so
           it is validated on its own: the history form offers the field, an
           empty one means today, and nothing lands on the history table. */
        $deliveryDate = $request->validate([
            'drop_date' => ['nullable', 'date'],
        ])['drop_date'] ?? null;

        /* the field is only about becoming delivered: a date left over from
           another status is ignored rather than silently recorded */
        if ($data['status'] !== Shipment::STATUS_DELIVERED) {
            $deliveryDate = null;
        }

        $this->assertDeliveryDateAllowed($deliveryDate, optional($shipment->pickup_date)->toDateString());

        $data['event_time'] = $data['event_time'] ?? now();
        $data['is_public'] = $request->boolean('is_public', true);
        $data['created_by'] = Auth::id();

        /* Marking it delivered records the day it happened: no date given means
           today, not a validation error. */
        $attributes = ['status' => $data['status']];

        if (filled($deliveryDate)) {
            $attributes['drop_date'] = $deliveryDate;
        }

        $attributes = Shipment::withDeliveryDefaults($attributes, $shipment);
        $recordedDate = $attributes['drop_date'] ?? null;
        $wasDefaulted = ! filled($deliveryDate) && $recordedDate !== null;

        $this->assertStatusChangeAllowed($shipment, $data['status'], $attributes + [
            'remarks' => $data['remarks'] ?? null,
        ]);

        $readinessTransition = $shipment->status !== $data['status'] && in_array($data['status'], Shipment::dispatchedStatuses(), true);
        $dispatchTransition = $shipment->status === Shipment::STATUS_PLANNING && $readinessTransition;
        $workflow = $shipment->project?->workflow;

        $oldStatus = $shipment->status;
        $oldProjectId = (int) $shipment->project_id;
        $notify = $request->boolean('notify_client', true);
        $balanceWarning = null;
        $readinessWarning = null;

        $authorizationError = DB::transaction(function () use ($shipment, $data, $attributes, $oldStatus, $oldProjectId, $notify, $dispatchTransition, $readinessTransition, $workflow, $expectedStatus, &$balanceWarning, &$readinessWarning) {
            $projects = $this->lockShipmentProjects([$oldProjectId]);
            $current = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            if ($expectedStatus !== null) $this->assertListStatusCurrent($current, $expectedStatus);
            if ($current->status !== $oldStatus || (int) $current->project_id !== $oldProjectId) {
                throw ValidationException::withMessages(['status' => 'The shipment status or project changed. Refresh the shipment before saving again.']);
            }
            $shipment->setRawAttributes($current->getAttributes(), true);
            if ($readinessTransition) {
                $currentWorkflow = $oldProjectId && $projects->has($oldProjectId)
                    ? ProjectWorkflow::query()->where('project_id', $oldProjectId)->lockForUpdate()->first() : null;
                if ((int) ($currentWorkflow?->id ?? 0) !== (int) ($workflow?->id ?? 0)) {
                    throw ValidationException::withMessages(['status' => 'The project workflow changed. Refresh the shipment before saving again.']);
                }
                $workflow = $currentWorkflow;
            }
            if ($dispatchTransition && $workflow) {
                $authorization = app(ShipmentDispatchAuthorization::class);
                $candidate = clone $shipment; $candidate->status = $data['status'];
                $lockedAssessment = $authorization->evaluateForTracking($candidate, $workflow, $authorization->rowsFromShipment($shipment, true), Auth::id(), true);
                try {
                    $this->assertTrackingAuthorization($lockedAssessment);
                } catch (ValidationException $error) {
                    // Preserve the locked, reviewable gate without creating
                    // a tracking entry or changing the shipment status.
                    return $error;
                }
                $readinessWarning = $this->dispatchReadinessWarning($shipment, $lockedAssessment);
                $balanceWarning = $this->dispatchBalanceWarning($shipment, $workflow);
            }
            $shipment->histories()->create($data);
            $shipment->update($attributes);
            if ($readinessTransition && ! $dispatchTransition && $workflow) {
                $readinessWarning = $this->laterDispatchReadinessWarning($shipment, $workflow);
            }

            if ($oldStatus !== $shipment->status) {
                $this->notifyClientOfStatus($shipment, $oldStatus, $notify);
            }

            return null;
        });
        if ($authorizationError) throw $authorizationError;

        if ($oldStatus !== $shipment->status) {
            ShipmentStatusChanged::dispatch($shipment->fresh(), $oldStatus);
        }
        $this->refreshProjectReadiness($shipment->fresh());

        $message = 'Tracking history added successfully.';

        if ($wasDefaulted) {
            $message .= ' The delivery date was recorded as '
                .Carbon::parse($recordedDate)->format('d M Y')
                .' because none was given — edit the shipment to correct it.';
        }

        return $this->withReadinessWarning($this->withBalanceWarning(back()->with('success', $message), $balanceWarning), $readinessWarning);
    }

    /** @return \Illuminate\Support\Collection<int, Project> */
    private function lockShipmentProjects(array $projectIds): \Illuminate\Support\Collection
    {
        $ids = collect($projectIds)->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values()->all();
        return $ids === [] ? collect() : Project::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private function assertListStatusCurrent(Shipment $shipment, string $expectedStatus): void
    {
        if ($shipment->status !== $expectedStatus) {
            throw ValidationException::withMessages([
                'status' => 'This shipment status changed since you opened the form. Review the current status before saving again.',
            ]);
        }
    }

    /**
     * A delivery date is *not* enforced here — a status change to delivered
     * fills today's date in instead (Shipment::withDeliveryDefaults), so the
     * operator is never blocked by a field they did not fill. What is still
     * refused is a hold or a delay with no explanation: that is noise in every
     * report downstream.
     *
     * @param  array<string, mixed>  $context
     */
    private function assertStatusChangeAllowed(Shipment $shipment, string $status, array $context): void
    {
        if ($status === $shipment->status) {
            return;
        }

        if (in_array($status, [Shipment::STATUS_CUSTOM_HOLD, Shipment::STATUS_DELAYED], true)
            && trim((string) ($context['remarks'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'remarks' => 'Add a remark explaining why the shipment is on hold or delayed.',
            ]);
        }
    }

    /** Packing, QC, approvals and paperwork remain factual readiness issues, not tracking blockers. */
    private function assertTrackingAuthorization(array $assessment): void
    {
        $evaluation = $assessment['evaluation'];
        $evaluation->loadMissing('activeOverride');
        if ($assessment['blocking_issues'] !== [] && $evaluation->effectiveResult() !== 'overridden') {
            throw ValidationException::withMessages([
                'status' => implode(' ', $assessment['blocking_issues']).' Review the shipment product and quantity before trying again.',
            ]);
        }
    }

    /** @return array{message: string, issues: array}|null */
    private function dispatchReadinessWarning(Shipment $shipment, array $assessment, bool $includeBlocking = false): ?array
    {
        $evaluation = $assessment['evaluation'] ?? null;
        $evaluation?->loadMissing('activeOverride');
        $issues = $assessment['warnings'];
        // An existing manager decision, or a later tracking change that was
        // never gated, does not make other outstanding controls complete.
        if ($includeBlocking || $evaluation?->effectiveResult() === 'overridden') {
            $issues = array_values(array_unique(array_merge($issues, $assessment['blocking_issues'])));
        }
        if ($issues === []) return null;

        return ['message' => 'Shipment '.$shipment->shipment_number.' was saved with outstanding dispatch checks. Please follow up on these items.',
            'issues' => $issues];
    }

    private function laterDispatchReadinessWarning(Shipment $shipment, ProjectWorkflow $workflow): ?array
    {
        $assessment = app(ShipmentDispatchAuthorization::class)->assessLaterStatus($shipment, $workflow, Auth::id());

        // Do not introduce new blockers for shipments already beyond Planning.
        return $this->dispatchReadinessWarning($shipment, $assessment, true);
    }

    /** @param array{message: string, issues: array}|null $warning */
    private function withReadinessWarning(RedirectResponse $redirect, ?array $warning): RedirectResponse
    {
        return $warning === null ? $redirect : $redirect->with('shipment_readiness_warning', $warning);
    }

    /**
     * Capture a financial snapshot under the same project lock as the status
     * write. Receipt writers do not all share that lock, so this is advice at
     * evaluation time, not a reservation. A financial override never pays a debt.
     *
     * @return array{message: string, detail: ?string}|null
     */
    private function dispatchBalanceWarning(Shipment $shipment, ProjectWorkflow $workflow): ?array
    {
        $evaluations = app(ProjectWorkflowGates::class)->evaluateAll($workflow, Auth::id());
        $balance = collect($evaluations)->firstWhere('gate_key', ProjectWorkflowGates::GATE_DISPATCH_BALANCE);
        if ($balance?->result === 'passed') {
            return null;
        }

        $canViewFinancials = Auth::user()?->hasPermission('sales.view') || Auth::user()?->hasPermission('projects.view');
        if (! $balance || ! data_get($balance->details, 'invoice_usable', false)) {
            $detail = ! $canViewFinancials ? null : (data_get($balance?->details, 'baseline_invoice_id')
                ? 'The selected Proforma or its continuing tax invoice is cancelled or unavailable.'
                : 'No project Proforma is selected.');

            return ['message' => 'Shipment '.$shipment->shipment_number.' was saved, but its Proforma balance cannot be verified. Please review it with Accounts.',
                'detail' => $detail];
        }

        // Operations staff can act on the warning without gaining access to
        // invoice amounts that their sales/project permissions do not expose.
        $detail = null;
        if ($canViewFinancials) {
            $currency = trim((string) $workflow->commercialInvoice()->value('currency'));
            $shortfall = CommonHelper::decimal((float) data_get($balance->details, 'shortfall', 0));
            $detail = 'Recorded shortfall: '.($currency !== '' ? $currency.' ' : '').$shortfall.'.';
        }

        return ['message' => 'Shipment '.$shipment->shipment_number.' was saved with an outstanding Proforma balance. Please follow up with Accounts; the amount remains due.',
            'detail' => $detail];
    }

    /** @param array{message: string, detail: ?string}|null $warning */
    private function withBalanceWarning(RedirectResponse $redirect, ?array $warning): RedirectResponse
    {
        if ($warning !== null) {
            $redirect->with('shipment_balance_warning', $warning['message']);
            if ($warning['detail'] !== null) $redirect->with('shipment_balance_warning_detail', $warning['detail']);
        }

        return $redirect;
    }

    /**
     * Tell the client's portal users that their shipment moved. Only for
     * shipments the client can already see (portal visibility switched on).
     */
    private function notifyClientOfStatus(Shipment $shipment, string $from, bool $requested = true): void
    {
        if (! $requested || ! $shipment->client_id || ! $shipment->show_client_portal) {
            return;
        }

        $label = $shipment->statusLabel();
        $url = \App\Services\PublicShareLinks::url($shipment);

        app(ClientPortalNotifier::class)->notifyClient(
            (int) $shipment->client_id,
            'Shipment '.$shipment->shipment_number.' is now '.$label,
            trim(($shipment->delay_reason ? $shipment->delay_reason."\n" : '')
                .'Previously '.((Shipment::statusOptions()[$from] ?? $from)).'. Track live status: '.$url),
            'shipment',
            'shipment',
            (int) $shipment->id,
            $url
        );
    }

    public function updateHistory(Request $request, ShipmentTrackingHistory $history): RedirectResponse
    {
        $data = $this->validatedHistoryData($request);
        $data['event_time'] = $data['event_time'] ?? $history->event_time ?? now();
        $data['is_public'] = $request->boolean('is_public');

        $warnings = DB::transaction(function () use ($history, $data) {
            $shipment = $this->lockHistoryShipment($history);
            $history = ShipmentTrackingHistory::query()->whereKey($history->id)->lockForUpdate()->firstOrFail();
            $history->update($data);

            return $this->syncShipmentStatusFromLatestHistory($shipment);
        });

        return $this->withReadinessWarning($this->withBalanceWarning(back()->with('success', 'Tracking history updated successfully.'), $warnings['balance']), $warnings['readiness']);
    }

    public function destroyHistory(ShipmentTrackingHistory $history): RedirectResponse
    {
        $warnings = DB::transaction(function () use ($history) {
            $shipment = $this->lockHistoryShipment($history);
            $history = ShipmentTrackingHistory::query()->whereKey($history->id)->lockForUpdate()->firstOrFail();
            $history->delete();

            return $this->syncShipmentStatusFromLatestHistory($shipment);
        });

        return $this->withReadinessWarning($this->withBalanceWarning(back()->with('success', 'Tracking history deleted successfully.'), $warnings['balance']), $warnings['readiness']);
    }

    /** Follow the project-before-shipment lock order used by dispatch writes. */
    private function lockHistoryShipment(ShipmentTrackingHistory $history): ?Shipment
    {
        $shipment = $history->shipment;
        if (! $shipment) return null;
        $projects = $this->lockShipmentProjects([$shipment->project_id]);
        $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->first();
        if ($locked && (int) $locked->project_id !== (int) $shipment->project_id) {
            throw ValidationException::withMessages(['status' => 'The shipment project changed. Refresh the tracking history and retry.']);
        }
        if ($locked) $locked->setRelation('project', $projects->get((int) $locked->project_id));

        return $locked;
    }

    public function storeAttachment(Request $request, Shipment $shipment): RedirectResponse
    {
        $request->validate([
            'attachment_photos' => ['required', 'array'],
            'attachment_photos.*' => ['required', 'file', 'max:8192'],
            'is_public' => ['nullable', 'boolean'],
            'document_type' => ['nullable', 'string', 'max:40'],
        ]);
        $this->validatePhotoAttachments($request);

        $this->storePhotoAttachments($request, $shipment, $request->boolean('is_public'));

        $parameters = ['shipment' => $shipment];
        if ($request->input('_shipment_tab') === 'documents') $parameters['tab'] = 'documents';
        return redirect()->route('shipments.show', $parameters)->withFragment('shipmentAttachments')
            ->with('success', 'Shipment attachments uploaded successfully.');
    }

    public function updateAttachment(Request $request, ShipmentAttachment $attachment): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_public' => ['nullable', 'boolean'],
            'document_type' => ['nullable', 'string', 'max:40'],
        ]);

        $attachment->update([
            'title' => $data['title'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
            'is_public' => $request->boolean('is_public'),
            'document_type' => $data['document_type'] ?? $attachment->document_type,
        ]);

        return back()->with('success', 'Shipment photo attachment updated successfully.');
    }

    public function destroyAttachment(ShipmentAttachment $attachment): RedirectResponse
    {
        if ($attachment->file_path) {
            Storage::disk('public')->delete($attachment->file_path);
        }

        $attachment->delete();

        return back()->with('success', 'Shipment photo attachment deleted successfully.');
    }
    
    public function togglePublic(Request $request, ShipmentAttachment $attachment)
    {
        $attachment->update([
            'is_public' => $request->boolean('is_public')
        ]);
    
        return response()->json([
            'success' => true,
            'is_public' => $attachment->is_public
        ]);
    }

    private function validatedHistoryData(Request $request): array
    {
        return $request->validate([
            'status' => ['required', 'in:planning,picked_up,in_transit,custom_hold,delayed,out_for_delivery,delivered,cancelled'],
            'location' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string'],
            'event_time' => ['nullable', 'date'],
            'is_public' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * A date the operator typed has to make sense: a delivery cannot happen
     * before the pickup it followed. An empty one is fine — it becomes today.
     */
    private function assertDeliveryDateAllowed(?string $deliveryDate, ?string $pickupDate): void
    {
        if (! filled($deliveryDate) || ! filled($pickupDate)) {
            return;
        }

        if (Carbon::parse($deliveryDate)->lt(Carbon::parse($pickupDate))) {
            throw ValidationException::withMessages([
                'drop_date' => 'The delivery date cannot be before the pickup date.',
            ]);
        }
    }

    /** @return array{balance: ?array, readiness: ?array} */
    private function syncShipmentStatusFromLatestHistory(?Shipment $shipment): array
    {
        $warnings = ['balance' => null, 'readiness' => null];
        if (! $shipment) return $warnings;

        // The history transaction may have opened a repeatable-read snapshot
        // before waiting on the project/shipment locks. Derive the status from
        // the latest committed history, not from that earlier snapshot.
        $latestHistory = $shipment->histories()->lockForUpdate()->first();
        if (! $latestHistory) return $warnings;

        $this->assertStatusChangeAllowed($shipment, $latestHistory->status, ['remarks' => $latestHistory->remarks]);
        $readinessTransition = $shipment->status !== $latestHistory->status
            && in_array($latestHistory->status, Shipment::dispatchedStatuses(), true);
        $dispatchTransition = $shipment->status === Shipment::STATUS_PLANNING && $readinessTransition;
        // Read a workflow that may have started while the history edit waited
        // for the project lock, rather than reusing the earlier snapshot.
        $workflow = $readinessTransition && $shipment->project
            ? ProjectWorkflow::query()->where('project_id', $shipment->project_id)->lockForUpdate()->first() : null;
        if ($dispatchTransition && $workflow) {
            // History edits/deletions derive a status under the same policy as
            // a new tracking entry, without treating warnings as completed or bypassing valid lines.
            $authorization = app(ShipmentDispatchAuthorization::class);
            $candidate = clone $shipment;
            $candidate->status = $latestHistory->status;
            $assessment = $authorization->evaluateForTracking($candidate, $workflow, $authorization->rowsFromShipment($shipment, true), Auth::id(), true);
            $this->assertTrackingAuthorization($assessment);
            $warnings['readiness'] = $this->dispatchReadinessWarning($shipment, $assessment);
            $warnings['balance'] = $this->dispatchBalanceWarning($shipment, $workflow);
        }

        /* The status is derived from history here, so the delivery default
           has to follow it: a history edit can make the row delivered. */
        $shipment->update(Shipment::withDeliveryDefaults(['status' => $latestHistory->status], $shipment));
        if ($readinessTransition && ! $dispatchTransition && $workflow) {
            $warnings['readiness'] = $this->laterDispatchReadinessWarning($shipment, $workflow);
        }

        return $warnings;
    }

    public function publicTrack(string $token): View
    {
        $shipment = Shipment::query()
            ->where('public_token', $token)
            ->with([
                'items',
                'publicAttachments',
                'histories' => fn ($q) => $q->where('is_public', true)->latest('event_time')->latest('id'),
            ])
            ->firstOrFail();

        return view('shipments.public', [
            'shipment' => $shipment,
            'statusOptions' => Shipment::statusOptions(),
        ]);
    }

    private function validatedData(Request $request, ?Shipment $shipment = null): array
    {
        $items = $request->input('items', []);
        if (! is_array($items)) {
            throw ValidationException::withMessages(['items' => 'Shipment lines must be a list of items.']);
        }
        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(['items.'.$index => 'Each shipment line must be an item.']);
            }
        }

        // Ignore only genuinely empty form-template rows. A partially entered
        // line must produce an error rather than disappear when syncItems replaces
        // the existing shipment lines.
        $request->merge([
            'items' => collect($items)
                ->filter(function (array $item): bool {
                    foreach (['project_product_id', 'product_name', 'sku', 'hs_code', 'declared_value', 'net_weight', 'gross_weight', 'description'] as $field) {
                        if (filled($item[$field] ?? null)) return true;
                    }
                    $quantity = $item['quantity'] ?? null;
                    if (filled($quantity) && (! is_numeric($quantity) || (float) $quantity !== 1.0)) return true;
                    if (filled($item['unit'] ?? null) && $item['unit'] !== 'pcs') return true;
                    // A new row's dropdown defaults to INR even when the
                    // shipment uses another currency; that alone is not data.
                    $currency = $item['currency'] ?? null;
                    return filled($currency) && ! in_array($currency, ['INR', 'RMB', 'USD'], true);
                })
                ->values()
                ->all(),
        ]);

        return $request->validate([
            'shipment_number' => ['nullable', 'string', 'max:255', 'unique:shipments,shipment_number,'.($shipment?->id ?? 'NULL')],
            'identity_name' => ['required', 'string', 'max:255'],
            'shipment_label' => ['nullable', 'string', 'max:255'],
            'shipment_type' => ['required', 'in:domestic,import,export'],
            'shipment_mode' => ['nullable', 'in:courier,air,sea,road,rail'],
            'pickup_date' => ['nullable', 'date'],
            'drop_date' => ['nullable', 'date', 'after_or_equal:pickup_date'],
            'client_id' => ['nullable', 'integer'],
            'vendor_id' => ['nullable', 'integer'],
            'project_id' => ['nullable', 'integer'],
            'show_client_portal' => ['nullable', 'boolean'],
            'from_name' => ['nullable', 'string', 'max:255'],
            'from_address' => ['nullable', 'string'],
            'from_city' => ['nullable', 'string', 'max:255'],
            'from_state' => ['nullable', 'string', 'max:255'],
            'from_country' => ['nullable', 'string', 'max:255'],
            'from_pincode' => ['nullable', 'string', 'max:30'],
            'from_email' => ['nullable', 'email', 'max:255'],
            'from_mobile' => ['nullable', 'string', 'max:40'],

            'to_name' => ['nullable', 'string', 'max:255'],
            'to_address' => ['nullable', 'string'],
            'to_city' => ['nullable', 'string', 'max:255'],
            'to_state' => ['nullable', 'string', 'max:255'],
            'to_country' => ['nullable', 'string', 'max:255'],
            'to_pincode' => ['nullable', 'string', 'max:30'],
            'to_email' => ['nullable', 'email', 'max:255'],
            'to_mobile' => ['nullable', 'string', 'max:40'],

            'logistic_partner' => ['nullable', 'string', 'max:255'],
            'tracking_number' => ['nullable', 'string', 'max:255'],
            'bill_of_entry_number' => ['nullable', 'string', 'max:255'],
            'eway_bill_number' => ['nullable', 'string', 'max:40'],
            'eway_bill_valid_until' => ['nullable', 'date'],
            'origin_port' => ['nullable', 'string', 'max:255'],
            'destination_port' => ['nullable', 'string', 'max:255'],

            'status' => ['required', 'in:planning,picked_up,in_transit,custom_hold,delayed,out_for_delivery,delivered,cancelled'],
            'eta_date' => ['nullable', 'date'],
            'delay_reason' => ['nullable', 'string', 'max:60'],
            'sales_invoice_id' => ['nullable', 'integer'],
            'notify_client' => ['nullable', 'boolean'],
            // Match the actual DECIMAL and unsigned integer storage limits;
            // reject excess precision instead of depending on MySQL rounding.
            'shipment_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'currency' => ['required', 'in:INR,RMB,USD'],
            'cost_borne_by' => ['required', 'in:shipper,receiver,misspack'],
            'package_count' => ['nullable', 'integer', 'min:0', 'max:4294967295'],
            'gross_weight' => ['nullable', 'numeric', 'min:0', 'max:999999999.999', 'decimal:0,3'],
            'chargeable_weight' => ['nullable', 'numeric', 'min:0', 'max:999999999.999', 'decimal:0,3'],
            'notes' => ['nullable', 'string'],

            'attachment_photos' => ['nullable', 'array'],
            'attachment_photos.*' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:8192'],

            'items' => ['nullable', 'array'],
            'items.*.project_product_id' => ['bail', Rule::requiredIf(fn () => filled($request->input('project_id'))), 'nullable', 'integer', Rule::exists('project_products', 'id')->where(fn ($query) => $query->where('project_id', $request->input('project_id')))],
            'items.*.product_name' => ['required', 'string', 'max:255'],
            'items.*.sku' => ['nullable', 'string', 'max:255'],
            'items.*.hs_code' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:999999999.999', 'decimal:0,3'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.declared_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'items.*.currency' => ['nullable', 'in:INR,RMB,USD'],
            'items.*.net_weight' => ['nullable', 'numeric', 'min:0', 'max:999999999.999', 'decimal:0,3'],
            'items.*.gross_weight' => ['nullable', 'numeric', 'min:0', 'max:999999999.999', 'decimal:0,3'],
            'items.*.description' => ['nullable', 'string'],
        ], [
            'items.*.project_product_id.required' => 'Select the matching project product for each shipment line.',
            'items.*.project_product_id.exists' => 'A selected product does not belong to this project. Choose it again.',
        ], [
            'items.*.project_product_id' => 'shipment product',
        ]);
    }

    private function validatePhotoAttachments(Request $request): void
    {
        $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic', 'heif', 'xls', 'xlsx', 'pdf', 'doc'];

        foreach ((array) $request->file('attachment_photos', []) as $index => $file) {
            if (! $file) {
                continue;
            }

            $extension = strtolower((string) $file->getClientOriginalExtension());

            if (! in_array($extension, $allowedExtensions, true)) {
                throw ValidationException::withMessages([
                    'attachment_photos.'.($index + 1) => 'Only JPG, JPEG, PNG, WEBP, GIF, HEIC and HEIF shipment photos are allowed. If documents then it should be XLS, XLSX, PDF and DOC file.',
                ]);
            }
        }
    }

    private function storePhotoAttachments(Request $request, Shipment $shipment, ?bool $forcePublic = null): void
    {
        $documentType = $request->input('document_type');

        foreach ((array) $request->file('attachment_photos', []) as $file) {
            if (! $file) {
                continue;
            }

            $mime = (string) $file->getMimeType();

            $shipment->attachments()->create([
                'attachment_type' => $documentType
                    ? 'document'
                    : (str_starts_with($mime, 'image/') ? 'photo' : 'document'),
                'document_type' => $documentType ?: null,
                'title' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                'file_path' => $file->store('shipments/photos', 'public'),
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $mime,
                'file_size' => $file->getSize(),
                'is_public' => $forcePublic ?? false,
                'sort_order' => 0,
                'uploaded_by' => Auth::id(),
            ]);
        }
    }

    private function syncItems(Shipment $shipment, array $items): void
    {
        $shipment->items()->delete();

        foreach ($items as $item) {
            if (blank($item['product_name'] ?? null)) {
                continue;
            }

            $shipment->items()->create([
                'project_product_id' => $item['project_product_id'] ?? null,
                'product_name' => $item['product_name'],
                'sku' => $item['sku'] ?? null,
                'hs_code' => $item['hs_code'] ?? null,
                'quantity' => $item['quantity'] ?? 1,
                'unit' => $item['unit'] ?? 'pcs',
                'declared_value' => $item['declared_value'] ?? null,
                'currency' => $item['currency'] ?? $shipment->currency,
                'net_weight' => $item['net_weight'] ?? null,
                'gross_weight' => $item['gross_weight'] ?? null,
                'description' => $item['description'] ?? null,
            ]);
        }
    }

    private function addHistory(Shipment $shipment, string $status, ?string $remarks = null, ?string $location = null): ShipmentTrackingHistory
    {
        return $shipment->histories()->create([
            'status' => $status,
            'location' => $location,
            'remarks' => $remarks,
            'event_time' => now(),
            'is_public' => true,
            'created_by' => Auth::id(),
        ]);
    }

    private function makeShipmentNumber(): string
    {
        $prefix = 'SHIP-';
        $next = str_pad((string) (Shipment::whereDate('created_at', today())->count() + 1), 4, '0', STR_PAD_LEFT);
        $number = $prefix.$next;

        while (Shipment::where('shipment_number', $number)->exists()) {
            $next = str_pad((string) ((int) $next + 1), 4, '0', STR_PAD_LEFT);
            $number = $prefix.$next;
        }

        return $number;
    }

    /**
     * Printable shipping marks (carton stickers) for a shipment.
     *
     * One mark per package by default — a 10-package shipment prints 10
     * stickers — and the operator can override the count with ?copies=N.
     */
    public function shippingMark(Request $request, Shipment $shipment): View
    {
        $default = max(1, (int) ($shipment->package_count ?: 1));
        $copies = (int) $request->query('copies', $default);
        $copies = max(1, min(48, $copies ?: 1));

        return view('shipments.shipping-mark', [
            'shipment' => $shipment,
            'copies' => $copies,
            /* the label is 85 × 130 mm: one sticker per label */
            'perPage' => 1,
            'modeOptions' => Shipment::modeOptions(),
        ]);
    }

    /**
     * From / To memory for the shipment form.
     *
     * GET /shipments/party-lookup?field=from&name=MissPack
     *   → the best known contact + address block for that name, plus the list
     *     of party names already used (for the datalist).
     */
    public function partyLookup(Request $request, ShipmentPartyDirectory $directory): JsonResponse
    {
        $field = $directory->normaliseField($request->query('field'));

        return response()->json($directory->payload($field, $request->query('name')));
    }

    /**
     * From / To names already used, for the form and quick-create datalists.
     */
    /**
     * Save the filter set currently on screen as a named view.
     */
    public function storeSavedView(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'is_shared' => ['nullable', 'boolean'],
        ]);

        app(SavedViews::class)->save(Auth::id(), 'shipments', $data['name'], $request->query(), $request->boolean('is_shared'));

        return back()->with('success', 'View "'.$data['name'].'" saved.');
    }

    public function destroySavedView(SavedView $savedView): RedirectResponse
    {
        abort_unless((int) $savedView->user_id === (int) Auth::id(), 403);

        app(SavedViews::class)->delete((int) Auth::id(), (int) $savedView->id);

        return back()->with('success', 'Saved view removed.');
    }

    /**
     * Add a cost head (freight, duty, CHA…) to a shipment. Paid heads post an
     * INR cashflow entry through the same ledger the rest of the ERP uses.
     */
    public function storeCost(Request $request, Shipment $shipment): RedirectResponse
    {
        $data = $this->validatedCostData($request);

        $cost = new ShipmentCost($data);
        $cost->shipment_id = $shipment->id;
        $cost->created_by = Auth::id();
        $cost->sort_order = (int) $shipment->costs()->max('sort_order') + 1;

        app(ShipmentCostLedger::class)->recalculateInr($cost);

        DB::transaction(function () use ($cost) {
            $cost->save();
            app(ShipmentCostCashflowSync::class)->sync($cost, $cost->isPaid());
        });

        return back()->with(
            'success',
            $cost->isPaid()
                ? 'Cost added and posted to the cashflow ledger.'
                : 'Cost added. Set the paid account when it is settled to post it to cashflow.'
        );
    }

    public function updateCost(Request $request, ShipmentCost $cost): RedirectResponse
    {
        $data = $this->validatedCostData($request);

        $cost->fill($data);
        app(ShipmentCostLedger::class)->recalculateInr($cost);

        DB::transaction(function () use ($cost) {
            $cost->save();
            app(ShipmentCostCashflowSync::class)->sync($cost, $cost->isPaid());
        });

        return back()->with('success', 'Cost updated.');
    }

    public function destroyCost(ShipmentCost $cost): RedirectResponse
    {
        DB::transaction(function () use ($cost) {
            app(ShipmentCostCashflowSync::class)->remove($cost);
            $cost->delete();
        });

        return back()->with('success', 'Cost removed.');
    }

    /**
     * Print-ready paperwork built from the shipment itself: a delivery
     * challan or one-page summary. Packaging Lists belong to their own module. Downloads a PDF when the dompdf
     * package is present, otherwise renders the same page for Print > Save as
     * PDF — the pattern already used by the cashflow reports.
     */
    /**
     * One sticker per open shipment on a single printable sheet — the "print
     * the board" button warehouses actually use, instead of opening each
     * shipment's shipping mark one by one.
     */
    public function stickers(Request $request): View
    {
        $copies = max(1, min(8, (int) $request->query('copies', 1)));
        $status = (string) $request->query('status', '');

        $shipments = Shipment::query()
            ->open()
            ->when(
                $status !== '' && array_key_exists($status, Shipment::statusOptions()),
                fn ($query) => $query->where('status', $status)
            )
            ->priorityOrder()
            ->limit(self::STICKER_SHEET_LIMIT)
            ->get();

        return view('shipments.stickers', [
            'shipments' => $shipments,
            'copies' => $copies,
            'status' => $status,
            'statusOptions' => Shipment::statusOptions(),
            'modeOptions' => Shipment::modeOptions(),
            'limit' => self::STICKER_SHEET_LIMIT,
            'perPage' => 1,
        ]);
    }

    public function printPack(Request $request, Shipment $shipment, string $document)
    {
        $views = [
            'delivery-challan' => 'shipments.print.delivery-challan',
            'summary' => 'shipments.print.summary',
        ];

        abort_unless(isset($views[$document]), 404);

        $shipment->load(['items', 'costs.vendor', 'attachments', 'client', 'project', 'salesInvoice', 'histories']);

        $documents = app(ShipmentDocuments::class);

        $viewData = [
            'shipment' => $shipment,
            'items' => $shipment->items,
            'costSummary' => $shipment->costSummary(),
            'checklist' => $documents->checklist($shipment),
            'documentSummary' => $documents->summary($shipment),
            'costHeads' => ShipmentCost::headOptions(),
            'statusOptions' => Shipment::statusOptions(),
            'modeOptions' => Shipment::modeOptions(),
            'printMode' => true,
        ];

        $fileName = $document.'-'.$shipment->shipment_number.'.pdf';

        if (class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
            return \Barryvdh\DomPDF\Facade\Pdf::loadView($views[$document], $viewData)
                ->setPaper('a4')
                ->download($fileName);
        }

        return response()->view($views[$document], $viewData + [
            'pdfFallbackMessage' => 'Use the print dialog and choose Save as PDF to download this shipment document.',
        ]);
    }

    private function validatedCostData(Request $request): array
    {
        $data = $request->validate([
            'cost_head' => ['required', 'in:'.implode(',', array_keys(ShipmentCost::headOptions()))],
            'label' => ['nullable', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'max:10'],
            'exchange_rate' => ['nullable', 'numeric', 'min:0'],
            'vendor_id' => ['nullable', 'integer'],
            'incurred_on' => ['nullable', 'date'],
            'document_number' => ['nullable', 'string', 'max:255'],
            'paid_account_id' => ['nullable', 'integer'],
            'payment_mode' => ['nullable', 'string', 'max:40'],
            'paid_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $data['currency'] = strtoupper($data['currency']);

        /* A bill in the base currency has no conversion to make, so it is
           stored at 1: a rate left over from another currency must never
           multiply a rupee amount. Entering a rate for a *foreign* bill is what
           the field is for; on a rupee bill there is nothing to convert. */
        if ($data['currency'] === 'INR') {
            $data['exchange_rate'] = 1;
        }

        if ($data['currency'] !== 'INR' && (float) ($data['exchange_rate'] ?? 0) <= 0) {
            throw ValidationException::withMessages([
                'exchange_rate' => 'Enter the exchange rate this bill was raised at, so the rupee value is right.',
            ]);
        }

        if (! empty($data['paid_account_id'])) {
            $data['paid_on'] = $data['paid_on'] ?? ($data['incurred_on'] ?? now()->toDateString());
            $data['payment_mode'] = CashflowEntry::normalisePaymentMode($data['payment_mode'] ?? null) ?: 'neft';
        } else {
            // Not settled yet: no cash moved, so nothing must look like a payment.
            $data['paid_on'] = null;
            $data['payment_mode'] = null;
        }

        return $data;
    }

    /**
     * The exchange rate each currency was last billed at, newest wins: the
     * shipment's own history first, then the rest of the book. The modal uses
     * it as the starting value for a foreign cost — the operator confirms a
     * number instead of inventing one, and a blank rate is never the reason a
     * freight bill cannot be entered.
     *
     * @return array<string, array{rate: string, on: string|null}>
     */
    private function lastCostRates(Shipment $shipment): array
    {
        $rates = [];

        $collect = function ($costs) use (&$rates) {
            foreach ($costs as $cost) {
                $currency = strtoupper((string) $cost->currency);

                if ($currency === 'INR' || (float) $cost->exchange_rate <= 0) {
                    continue;
                }

                $rates[$currency] = [
                    'rate' => rtrim(rtrim(number_format((float) $cost->exchange_rate, 6, '.', ''), '0'), '.'),
                    'on' => optional($cost->incurred_on)->format('d M Y') ?: optional($cost->created_at)->format('d M Y'),
                ];
            }
        };

        $columns = ['currency', 'exchange_rate', 'incurred_on', 'created_at'];

        /* oldest first, so the newest rate per currency is the one that stays */
        $collect(ShipmentCost::query()->orderBy('id')->get($columns));
        $collect($shipment->costs()->orderBy('id')->get($columns));

        return $rates;
    }

    /**
     * Sales invoices this shipment can be measured against (its client's).
     */
    private function invoiceOptions(Shipment $shipment)
    {
        if (! class_exists(SalesInvoice::class)) {
            return collect();
        }

        return SalesInvoice::query()
            ->when($shipment->client_id, fn ($query) => $query->where('client_id', $shipment->client_id))
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'invoice_number', 'total_amount', 'currency', 'invoice_date', 'status']);
    }

    private function paidAccounts()
    {
        if (! class_exists(CashflowAccount::class)) {
            return collect();
        }

        return CashflowAccount::query()->orderBy('account_name')->get(['id', 'account_name', 'account_type']);
    }

    private function partyNames(): array
    {
        $directory = app(ShipmentPartyDirectory::class);

        return [
            'from' => $directory->names('from'),
            'to' => $directory->names('to'),
        ];
    }

    /**
     * The list query shared by the index, its counters and its money totals,
     * so a new filter only has to be added in one place.
     */
    /**
     * When the request carries ?saved_view=ID, the saved query is what should
     * be rendered — this turns it back into the URL the list already speaks.
     *
     * @return array<string, string>
     */
    private function resolveSavedView(Request $request): array
    {
        $id = (int) $request->query('saved_view', 0);

        if (! $id) {
            return [];
        }

        $view = SavedView::query()
            ->where('module', 'shipments')
            ->where(function ($query) {
                $query->where('user_id', Auth::id())->orWhere('is_shared', true);
            })
            ->find($id);

        return $view ? app(SavedViews::class)->queryFor($view) : [];
    }

    private function filteredQuery(Request $request, bool $withAttention = true)
    {
        $search = $request->query('search');
        $status = $request->query('status', 'all');
        $type = $request->query('type', 'all');
        $currency = $request->query('currency', 'all');
        $fromDate = DateRanges::normalise($request->query('from_date'));
        $toDate = DateRanges::normalise($request->query('to_date'));

        return Shipment::query()
            ->search($search)
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($type !== 'all', fn ($q) => $q->where('shipment_type', $type))
            ->when($currency !== 'all', fn ($q) => $q->where('currency', $currency))
            ->when($fromDate, fn ($q) => $q->whereDate('pickup_date', '>=', $fromDate))
            ->when($toDate, fn ($q) => $q->whereDate('pickup_date', '<=', $toDate))
            ->when($withAttention, fn ($q) => $q->attention($request->query('attention')));
    }

    /**
     * How many shipments sit behind each "needs attention" chip, using the
     * filters already on screen — so the counts never lie about the list.
     *
     * @return array<string, int>
     */
    private function attentionCounts(Request $request): array
    {
        $counts = [];

        foreach (['needs_attention', 'overdue', 'due_soon', 'hold', 'docs_pending', 'eway_expiring'] as $type) {
            $counts[$type] = $this->filteredQuery($request, false)->attention($type)->count();
        }

        return $counts;
    }

    /**
     * Money spent as per the entries currently being listed, in rupees.
     *
     * Every cost head carries the rupee value it was booked at (the ledger writes
     * it at the rate used on the day), so the total is the sum of those numbers
     * — no rate is re-applied here and two currencies are never added as bare
     * figures.
     *
     * A shipment that still carries only the old single "Shipment Cost" figure
     * has no per-head rate to convert with, so it counts once it is billed in
     * rupees; a foreign legacy figure stays out of the total until its heads
     * are captured, rather than being converted at a rate nobody recorded.
     */
    private function spendInr(Request $request): float
    {
        $shipmentIds = $this->filteredQuery($request)->select('id');

        $inr = (float) ShipmentCost::query()
            ->whereIn('shipment_id', $shipmentIds)
            ->sum('amount_in_inr');

        $legacyInr = (float) $this->filteredQuery($request)
            ->whereDoesntHave('costs')
            ->whereNotNull('shipment_cost')
            ->whereRaw("COALESCE(NULLIF(currency, ''), 'INR') = 'INR'")
            ->sum('shipment_cost');

        return round($inr + $legacyInr, 2);
    }

    private function refreshProjectReadiness(Shipment $shipment): void
    {
        if ($workflow = $shipment->project?->workflow) {
            app(\App\Services\ProjectOperationalReadiness::class)->evaluateAll($workflow, Auth::id());
            if ($shipment->status === Shipment::STATUS_PLANNING) {
                $authorization = app(ShipmentDispatchAuthorization::class);
                $authorization->evaluate($shipment, $workflow, $authorization->rowsFromShipment($shipment), Auth::id());
            }
        }
    }

    private function dispatchAuthorizationEvaluation(Shipment $shipment): ?\App\Models\ProjectGateEvaluation
    {
        $workflow = $shipment->project?->workflow;
        if (! $shipment->exists || ! $workflow) return null;
        $evaluation = $workflow->evaluations()->where('gate_key', ShipmentDispatchAuthorization::GATE_KEY)->with('activeOverride.approver')->latest('evaluated_at')->latest('id')->first();
        return (int)data_get($evaluation?->details, 'shipment_id') === (int)$shipment->id ? $evaluation : null;
    }

    private function projectShipmentItemDefaults(Project $project): \Illuminate\Support\Collection
    {
        $products = $project->products()->where('status', '!=', 'cancelled')->orderBy('sort_order')->get();
        $reserved = ShipmentItem::query()
            ->whereIn('project_product_id', $products->pluck('id'))
            ->whereHas('shipment', fn ($query) => $query->where('status', '!=', Shipment::STATUS_CANCELLED))
            ->selectRaw('project_product_id, SUM(quantity) as aggregate')
            ->groupBy('project_product_id')
            ->pluck('aggregate', 'project_product_id');

        return $products->map(function (ProjectProduct $product) use ($project, $reserved) {
            $quantity = round(max((float) $product->quantity - (float) ($reserved[$product->id] ?? 0), 0), 3);
            if ($quantity <= 0) return null;

            return [
                'project_product_id' => $product->id,
                'product_name' => $product->product_name,
                'sku' => $product->sku,
                'hs_code' => data_get($product->product_snapshot, 'hs_code'),
                'quantity' => $quantity,
                'unit' => $product->unit ?: 'pcs',
                'declared_value' => round($quantity * (float) $product->unit_price, 2),
                'currency' => $product->currency ?: $project->currency ?: 'INR',
                'net_weight' => null,
                'gross_weight' => null,
                'description' => data_get($product->product_snapshot, 'description'),
            ];
        })->filter()->values();
    }

    private function formData(Shipment $shipment): array
    {
        $productOptions = ProjectProduct::query()
            ->with('project:id,name,project_number')
            ->when($shipment->project_id,
                fn ($query) => $query->where('project_id', $shipment->project_id),
                fn ($query) => $query->where('status', '!=', 'cancelled')->limit(1000))
            ->orderBy('project_id')->orderBy('sort_order')->get();

        return [
            'shipment' => $shipment,
            'statusOptions' => Shipment::statusOptions(),
            'typeOptions' => Shipment::typeOptions(),
            'currencyOptions' => Shipment::currencyOptions(),
            'costBorneByOptions' => Shipment::costBorneByOptions(),
            'modeOptions' => Shipment::modeOptions(),
            // From / To memory: names already used, so the form can suggest
            // and prefill them without another round trip on page load.
            'partyNames' => $this->partyNames(),
            'documentTypes' => ShipmentDocuments::labels(),
            'documentChecklist' => app(ShipmentDocuments::class)->checklist($shipment),
            'documentSummary' => app(ShipmentDocuments::class)->summary($shipment),
            'costHeads' => ShipmentCost::headOptions(),
            'costTotals' => $shipment->costSummary(),
            'invoiceOptions' => $this->invoiceOptions($shipment),
            'projectProductOptions' => $productOptions,
            'shipmentItemsFrozen' => $shipment->exists && $shipment->status !== Shipment::STATUS_PLANNING,
            'dispatchAuthorizationEvaluation' => $this->dispatchAuthorizationEvaluation($shipment),
            'paymentModeOptions' => CashflowEntry::paymentModeOptions(),
            'paidAccounts' => $this->paidAccounts(),
            /* the rate each currency was last billed at — offered as the
               starting value so a foreign cost is confirmed, not guessed */
            'lastCostRates' => $this->lastCostRates($shipment),
        ];
    }
}

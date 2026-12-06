<?php

namespace App\Services;

use App\Models\PackagingList;
use App\Models\PackagingListCarton;
use App\Models\PackagingListEditHistory as EditHistory;
use App\Models\PackagingListItem;
use App\Models\Shipment;
use App\Models\ShipmentPackingAllocation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Immutable before/after evidence for changes to an issued packaging list. */
class PackagingListEditHistory
{
    private const LIST_FIELDS = [
        'packing_number', 'packing_date', 'invoice_number', 'transport_mode', 'status',
        'source_type', 'source_id', 'vendor_id', 'client_id', 'project_id', 'shipment_id',
        'sales_invoice_id', 'purchase_invoice_id', 'from_name', 'from_address', 'from_contact',
        'from_email', 'bill_to_name', 'bill_to_address', 'ship_to_name', 'ship_to_address',
        'declaration', 'customer_signature', 'supplier_signature', 'notes', 'total_cartons',
        'total_net_weight', 'total_gross_weight', 'total_cbm', 'packing_owner_id',
        'auto_generated', 'packing_warnings', 'print_columns', 'print_settings',
    ];

    private const CARTON_FIELDS = [
        'carton_label', 'packing_group', 'packing_mode', 'carton_number', 'carton_type',
        'shipping_mark', 'material', 'pallet_number', 'seal_number', 'carton_count',
        'length_cm', 'width_cm', 'height_cm', 'net_weight_per_carton',
        'gross_weight_per_carton', 'tare_weight', 'is_fragile', 'keep_dry', 'this_side_up',
        'is_stackable', 'is_hazardous', 'handling_instructions', 'sort_order',
    ];

    private const ITEM_FIELDS = [
        'product_id', 'project_product_id', 'source_type', 'source_item_id', 'source_quantity',
        'previously_packed_quantity', 'item_description', 'sku', 'customer_item_code', 'hs_code',
        'batch_number', 'manufactured_at', 'expires_at', 'country_of_origin', 'unit_net_weight',
        'unit_gross_weight', 'packing_instructions', 'remarks', 'quantity_per_carton',
        'total_quantity', 'unit', 'serial_numbers', 'sort_order',
    ];

    public function available(): bool
    {
        return Schema::hasTable('packaging_list_edit_histories')
            && Schema::hasTable('packaging_lists')
            && Schema::hasTable('packaging_list_cartons')
            && Schema::hasTable('packaging_list_items');
    }

    /**
     * The dispatched shipment allocations that depend on this list's current
     * item rows. They are captured before those rows are replaced and retained
     * inside the immutable edit-history snapshot.
     */
    public function dispatchedEvidence(PackagingList $list, bool $lockSources = false): array
    {
        if (! $list->exists) {
            return [];
        }

        $evidence = [];
        if (Schema::hasTable('shipment_packing_allocations')) {
            $query = ShipmentPackingAllocation::query()
                ->whereHas('packagingListItem.carton', fn ($query) => $query->where('packaging_list_id', $list->id))
                ->whereHas('shipmentItem.shipment', fn ($query) => $query->whereIn('status', Shipment::dispatchedStatuses()))
                ->with([
                    'packagingListItem.carton',
                    'shipmentItem.shipment',
                    'projectProduct',
                ])
                ->orderBy('shipment_packing_allocations.id');

            if ($lockSources) {
                $query->lockForUpdate();
            }

            $evidence = $query->get()->map(function (ShipmentPackingAllocation $allocation): array {
                $packingItem = $allocation->packagingListItem;
                $carton = $packingItem?->carton;
                $shipmentItem = $allocation->shipmentItem;
                $shipment = $shipmentItem?->shipment;

                return [
                    'evidence_type' => 'packing_allocation',
                    'allocation_id' => $allocation->id,
                    'shipment_id' => $shipment?->id,
                    'shipment_number' => $shipment?->shipment_number,
                    'shipment_status' => $shipment?->status,
                    'shipment_item_id' => $shipmentItem?->id,
                    'shipment_product_name' => $shipmentItem?->product_name,
                    'shipment_quantity' => $shipmentItem ? (float) $shipmentItem->quantity : null,
                    'allocated_quantity' => (float) $allocation->allocated_quantity,
                    'project_product_id' => $allocation->project_product_id,
                    'project_product_name' => $allocation->projectProduct?->product_name,
                    'packaging_list_item_id' => $packingItem?->id,
                    'packaging_list_carton_id' => $carton?->id,
                    'carton_label' => $carton?->carton_label,
                    'carton_number' => $carton?->carton_number,
                    'packed_item_description' => $packingItem?->item_description,
                    'packed_quantity' => $packingItem ? (float) $packingItem->total_quantity : null,
                    'unit' => $packingItem?->unit,
                ];
            })->values()->all();
        }

        // Older lists can be linked directly to a dispatched shipment without
        // allocation rows. They still count as downstream evidence and require
        // acknowledgement before an edit detaches the list from that shipment.
        if ($list->shipment_id && Schema::hasTable('shipments')) {
            $shipmentQuery = Shipment::query()
                ->whereKey($list->shipment_id)
                ->whereIn('status', Shipment::dispatchedStatuses());
            if ($lockSources) {
                $shipmentQuery->lockForUpdate();
            }
            $shipment = $shipmentQuery->first(['id', 'shipment_number', 'status']);
            $hasAllocatedEvidence = $shipment && collect($evidence)->contains(
                fn (array $row) => (int) ($row['shipment_id'] ?? 0) === (int) $shipment->id
            );

            if ($shipment && ! $hasAllocatedEvidence) {
                $evidence[] = [
                    'evidence_type' => 'direct_shipment_link',
                    'allocation_id' => null,
                    'shipment_id' => $shipment->id,
                    'shipment_number' => $shipment->shipment_number,
                    'shipment_status' => $shipment->status,
                    'shipment_item_id' => null,
                    'shipment_product_name' => null,
                    'shipment_quantity' => null,
                    'allocated_quantity' => null,
                    'project_product_id' => null,
                    'project_product_name' => null,
                    'packaging_list_item_id' => null,
                    'packaging_list_carton_id' => null,
                    'carton_label' => null,
                    'carton_number' => null,
                    'packed_item_description' => null,
                    'packed_quantity' => null,
                    'unit' => null,
                ];
            }
        }

        return $evidence;
    }

    public function snapshot(PackagingList $list, bool $lockSources = false): array
    {
        if (! $this->available()) {
            throw ValidationException::withMessages([
                'packaging_list' => 'Run the packaging-list edit-history migration before editing a list. No change was saved.',
            ]);
        }

        $cartonQuery = PackagingListCarton::query()
            ->where('packaging_list_id', $list->id)
            ->orderBy('sort_order')->orderBy('id');
        if ($lockSources) {
            $cartonQuery->lockForUpdate();
        }
        $cartons = $cartonQuery->get();
        $cartonIds = $cartons->modelKeys();

        $items = collect();
        if ($cartonIds !== []) {
            $itemQuery = PackagingListItem::query()
                ->whereIn('packaging_list_carton_id', $cartonIds)
                ->orderBy('sort_order')->orderBy('id');
            if ($lockSources) {
                $itemQuery->lockForUpdate();
            }
            $items = $itemQuery->get()->groupBy('packaging_list_carton_id');
        }

        return [
            'list' => $list->only(self::LIST_FIELDS),
            'cartons' => $cartons->map(fn (PackagingListCarton $carton): array => [
                'id' => $carton->id,
                'attributes' => $carton->only(self::CARTON_FIELDS),
                'items' => ($items->get($carton->id) ?? collect())->map(fn (PackagingListItem $item): array => [
                    'id' => $item->id,
                    'attributes' => $item->only(self::ITEM_FIELDS),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    public function record(
        PackagingList $list,
        array $before,
        array $after,
        array $downstreamEvidence,
        ?string $reason
    ): EditHistory {
        if (! $this->available()) {
            throw ValidationException::withMessages([
                'packaging_list' => 'Run the packaging-list edit-history migration before editing a list. No change was saved.',
            ]);
        }

        $actor = Auth::user();
        $payload = [
            'packaging_list_id' => $list->id,
            'packing_number' => (string) ($before['list']['packing_number'] ?? $list->packing_number),
            'project_id' => $before['list']['project_id'] ?? $list->project_id,
            'actor_id' => $actor?->id,
            'actor_name' => $actor?->name ?: 'Internal Team',
            'change_reason' => $reason,
            'before_snapshot' => $before,
            'after_snapshot' => $after,
            'downstream_evidence' => $downstreamEvidence,
        ];
        $payload['content_hash'] = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return EditHistory::query()->create($payload);
    }
}

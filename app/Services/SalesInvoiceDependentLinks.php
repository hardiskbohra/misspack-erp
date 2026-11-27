<?php

namespace App\Services;

use App\Models\SalesInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Detach operational links without deleting shipments, packing lists or project history. */
class SalesInvoiceDependentLinks
{
    /** The invoice and related projects are locked by the caller's transaction. */
    public function detach(SalesInvoice $invoice, ?SalesInvoice $source = null): array
    {
        $snapshot = ['shipments' => [], 'packaging_lists' => [], 'packaging_items' => [], 'workflows' => []];
        if (Schema::hasTable('shipments') && Schema::hasColumn('shipments', 'sales_invoice_id')) {
            $rows = DB::table('shipments')->where('sales_invoice_id', $invoice->id)->lockForUpdate()->get();
            $snapshot['shipments'] = $rows->map(fn ($row) => (array) $row)->all();
            DB::table('shipments')->where('sales_invoice_id', $invoice->id)->update(['sales_invoice_id' => null]);
        }
        if (Schema::hasTable('packaging_lists') && Schema::hasColumn('packaging_lists', 'sales_invoice_id')) {
            $hasSource = Schema::hasColumn('packaging_lists', 'source_type') && Schema::hasColumn('packaging_lists', 'source_id');
            $rows = DB::table('packaging_lists')->where(function ($query) use ($invoice, $hasSource) {
                $query->where('sales_invoice_id', $invoice->id);
                if ($hasSource) $query->orWhere(fn ($source) => $source->where('source_type', 'sales_invoice')->where('source_id', $invoice->id));
            })->lockForUpdate()->get();
            $snapshot['packaging_lists'] = $rows->map(fn ($row) => (array) $row)->all();
            DB::table('packaging_lists')->where('sales_invoice_id', $invoice->id)->update(['sales_invoice_id' => null]);
            if (Schema::hasColumn('packaging_lists', 'source_type') && Schema::hasColumn('packaging_lists', 'source_id')) {
                DB::table('packaging_lists')->where('source_type', 'sales_invoice')->where('source_id', $invoice->id)
                    ->update(['source_type' => null, 'source_id' => null]);
            }
        }
        if (Schema::hasTable('packaging_list_items') && Schema::hasColumn('packaging_list_items', 'source_item_id')) {
            $ids = $invoice->items()->pluck('id');
            $rows = DB::table('packaging_list_items')->where('source_type', 'sales_invoice')->whereIn('source_item_id', $ids)->lockForUpdate()->get();
            $snapshot['packaging_items'] = $rows->map(fn ($row) => (array) $row)->all();
            DB::table('packaging_list_items')->where('source_type', 'sales_invoice')->whereIn('source_item_id', $ids)
                ->update(['source_type' => null, 'source_item_id' => null]);
        }
        if (Schema::hasTable('project_workflows') && Schema::hasColumn('project_workflows', 'commercial_sales_invoice_id')) {
            $rows = DB::table('project_workflows')->where('commercial_sales_invoice_id', $invoice->id)->lockForUpdate()->get();
            $snapshot['workflows'] = $rows->map(fn ($row) => (array) $row)->all();
            foreach ($rows as $row) {
                $replacement = $source && (int) $source->project_id === (int) $row->project_id ? $source->id : null;
                DB::table('project_workflows')->where('id', $row->id)->update(['commercial_sales_invoice_id' => $replacement]);
            }
        }
        return $snapshot;
    }

    /** Recompute gates after the invoice deletion has actually occurred. */
    public function refresh(array $snapshot, ?int $projectId): void
    {
        $projects = collect($snapshot['workflows'])->pluck('project_id')->push($projectId)->filter()->unique();
        foreach ($projects as $id) {
            if (Schema::hasTable('project_gate_evaluations')) {
                $workflow = \App\Models\ProjectWorkflow::where('project_id', $id)->lockForUpdate()->first();
                if ($workflow) app(ProjectWorkflowGates::class)->evaluateAll($workflow, auth()->id());
            }
            app(ProjectProducts::class)->refreshWorkflow((int) $id);
        }
    }
}

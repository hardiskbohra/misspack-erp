<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectFinancialClosure as Closure;
use App\Models\ProjectLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ProjectFinancialClosure
{
    public const GATE = 'commercial_closure';
    public const CONTROLLED_STEPS = [self::GATE];

    public function snapshot(Project $project, bool $current = false): array
    {
        $project->loadMissing([
            'taxInvoices.payments', 'taxInvoices.cashflowAllocations.cashflowEntry',
            'proformaInvoices.payments', 'proformaInvoices.cashflowAllocations.cashflowEntry', 'proformaInvoices.convertedInvoice',
            'bills.payments', 'bills.cashflowAllocations.cashflowEntry',
        ]);

        if (\Illuminate\Support\Facades\Schema::hasTable('purchase_payment_splits')) {
            $project->loadMissing('bills.paymentSplits.payment');
        }

        $sales = $project->taxInvoices->concat($project->proformaInvoices)
            ->filter(fn ($invoice) => $invoice->countsTowardsProject())
            ->sortBy('id')->values();
        $bills = $project->bills
            ->filter(fn ($bill) => $bill->status !== 'cancelled')
            ->sortBy('id')->values();

        $receivables = $sales->map(fn ($invoice) => [
            'source_type' => 'sales_invoice',
            'source_id' => $invoice->id,
            'document_number' => $invoice->invoice_number,
            'document_type' => $invoice->invoice_type,
            'status' => $invoice->status,
            'currency' => strtoupper((string) ($invoice->currency ?: 'INR')),
            'document_total' => $invoice->receivableTotal(),
            'allocated_receipts' => round($invoice->receivedAmount(), 3),
            'outstanding' => round($invoice->balanceDue(), 3),
            'advance' => round($invoice->advanceAmount(), 3),
            'settlement_sources' => $invoice->payments->map(fn ($entry) => [
                'source' => 'direct_cashflow', 'id' => $entry->id, 'date' => $entry->entry_date?->format('Y-m-d'),
                'credit' => round((float) $entry->credit_amount, 3), 'debit' => round((float) $entry->debit_amount, 3),
                'currency' => strtoupper((string) ($entry->currency ?: $invoice->currency ?: 'INR')),
                'accounting_status' => $entry->accounting_status, 'updated_at' => $entry->updated_at?->toISOString(),
            ])->concat($invoice->cashflowAllocations->map(fn ($allocation) => [
                'source' => 'cashflow_allocation', 'id' => $allocation->id, 'cashflow_entry_id' => $allocation->cashflow_entry_id,
                'amount' => round((float) $allocation->amount, 3), 'document_amount' => round($allocation->documentAmount(), 3),
                'currency' => strtoupper((string) ($allocation->currency ?: 'INR')), 'document_currency' => strtoupper((string) ($allocation->document_currency ?: $invoice->currency ?: 'INR')),
                'accounting_status' => $allocation->cashflowEntry?->accounting_status, 'updated_at' => $allocation->updated_at?->toISOString(),
            ]))->values()->all(),
            'updated_at' => $invoice->updated_at?->toISOString(),
        ])->all();

        $payables = $bills->map(fn ($bill) => [
            'source_type' => 'purchase_bill',
            'source_id' => $bill->id,
            'document_number' => $bill->display_number,
            'document_type' => $bill->invoice_type,
            'status' => $bill->status,
            'currency' => strtoupper((string) ($bill->currency ?: 'INR')),
            'document_total' => round((float) $bill->total_amount, 3),
            'allocated_payments' => round($bill->paidAmount(), 3),
            'outstanding' => round($bill->balanceDue(), 3),
            'advance' => round($bill->advanceAmount(), 3),
            'settlement_sources' => $bill->payments->map(fn ($entry) => [
                'source' => 'vendor_ledger', 'id' => $entry->id, 'cashflow_entry_id' => $entry->cashflow_entry_id,
                'date' => $entry->transaction_date?->format('Y-m-d'), 'amount' => round((float) $entry->foreign_amount, 3),
                'currency' => strtoupper((string) ($entry->foreign_currency ?: $bill->currency ?: 'INR')),
                'status' => $entry->status, 'updated_at' => $entry->updated_at?->toISOString(),
            ])->concat(($bill->relationLoaded('paymentSplits') ? $bill->paymentSplits : collect())
                ->filter(fn ($split) => $split->payment && $split->payment->transaction_type === 'debit' && $split->payment->status !== 'cancelled')
                ->map(fn ($split) => [
                    'source' => 'vendor_payment_split', 'id' => $split->id,
                    'vendor_payment_entry_id' => $split->vendor_payment_entry_id,
                    'cashflow_entry_id' => $split->payment->cashflow_entry_id,
                    'date' => $split->payment->transaction_date?->format('Y-m-d'),
                    'amount' => round((float) $split->amount, 3),
                    'currency' => strtoupper((string) ($split->payment->foreign_currency ?: $bill->currency ?: 'INR')),
                    'status' => $split->payment->status,
                    'updated_at' => $split->updated_at?->toISOString(),
                    'payment_updated_at' => $split->payment->updated_at?->toISOString(),
                ]))->concat($bill->cashflowAllocations->map(fn ($allocation) => [
                'source' => 'cashflow_allocation', 'id' => $allocation->id, 'cashflow_entry_id' => $allocation->cashflow_entry_id,
                'amount' => round((float) $allocation->amount, 3), 'document_amount' => round($allocation->documentAmount(), 3),
                'currency' => strtoupper((string) ($allocation->currency ?: 'INR')), 'document_currency' => strtoupper((string) ($allocation->document_currency ?: $bill->currency ?: 'INR')),
                'accounting_status' => $allocation->cashflowEntry?->accounting_status, 'updated_at' => $allocation->updated_at?->toISOString(),
            ]))->values()->all(),
            'updated_at' => $bill->updated_at?->toISOString(),
        ])->all();

        $unallocated = app(UnallocatedCashflows::class)->forProject($project->id)['entries']
            ->sortBy('id')->map(fn ($entry) => [
                'source_type' => 'cashflow_entry',
                'source_id' => $entry->id,
                'entry_date' => $entry->entry_date?->format('Y-m-d'),
                'transaction_type' => $entry->transaction_type,
                'particular' => $entry->particular,
                'reference' => $entry->bank_reference_number ?: $entry->invoice_bill_number,
                'currency' => strtoupper((string) ($entry->currency ?: 'INR')),
                'amount_moved' => round($entry->amountMoved(), 3),
                'allocated' => round($entry->allocatedAmount(), 3),
                'unallocated' => round($entry->unallocatedAmount(), 3),
                'accounting_status' => $entry->accounting_status,
                'allocation_sources' => $entry->allocations->sortBy('id')->map(fn ($allocation) => [
                    'id' => $allocation->id, 'project_id' => $allocation->project_id,
                    'sales_invoice_id' => $allocation->sales_invoice_id, 'purchase_invoice_id' => $allocation->purchase_invoice_id,
                    'amount' => round((float) $allocation->amount, 3), 'document_amount' => round($allocation->documentAmount(), 3),
                    'updated_at' => $allocation->updated_at?->toISOString(),
                ])->values()->all(),
                'updated_at' => $entry->updated_at?->toISOString(),
            ])->values()->all();

        $totals = [
            'receivables' => $this->totals($receivables, 'outstanding'),
            'payables' => $this->totals($payables, 'outstanding'),
            'client_advances' => $this->totals($receivables, 'advance'),
            'vendor_advances' => $this->totals($payables, 'advance'),
            'unallocated_client_cash' => $this->totals(array_values(array_filter($unallocated, fn ($row) => $row['transaction_type'] === 'credit')), 'unallocated'),
            'unallocated_vendor_cash' => $this->totals(array_values(array_filter($unallocated, fn ($row) => $row['transaction_type'] === 'debit')), 'unallocated'),
        ];
        $snapshot = [
            'schema_version' => 1,
            'project_id' => $project->id,
            'project_number' => $project->project_number,
            'receivables' => $receivables,
            'payables' => $payables,
            'unallocated_cash' => $unallocated,
            'totals' => $totals,
            'open_operational_steps' => [],
            'workflow_retired' => true,
        ];
        $snapshot['has_outstanding_financials'] = collect($totals)->flatten()->contains(fn ($amount) => (float) $amount >= 0.001);
        // Workflow controls are no longer a condition for a project financial decision.
        $snapshot['operationally_ready'] = true;
        $snapshot['content_hash'] = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $snapshot;
    }

    public function close(Project $project, int $userId, bool $acceptOutstanding = false, ?string $reason = null, ?string $expectedDate = null): Closure
    {
        $actor = User::query()->find($userId);
        abort_unless($actor && $actor->hasPermission($acceptOutstanding ? 'projects.override' : 'projects.manage'), 403);
        if ($acceptOutstanding) {
            Validator::make(
                ['expected_resolution_date' => $expectedDate],
                ['expected_resolution_date' => ['required', 'date', 'after_or_equal:today']]
            )->validate();
        }

        $reason = trim((string) $reason);
        $minimumReasonLength = $acceptOutstanding ? 20 : 10;
        if (mb_strlen($reason) < $minimumReasonLength || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Provide a closure reason of '.$minimumReasonLength.' to 2000 characters.']);
        }

        return DB::transaction(function () use ($project, $userId, $acceptOutstanding, $reason, $expectedDate) {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            if (in_array($locked->status, Project::closureStatuses(), true)) {
                throw ValidationException::withMessages(['closure' => 'This project already has a closure decision. Reopen it before recording another.']);
            }

            $snapshot = $this->snapshot($locked, true);
            if ($snapshot['has_outstanding_financials'] && ! $acceptOutstanding) {
                throw ValidationException::withMessages(['closure' => 'Financial obligations remain. Use the separate administrator close-with-outstanding action or keep the project open.']);
            }
            if ($acceptOutstanding && ! $snapshot['has_outstanding_financials']) {
                throw ValidationException::withMessages(['closure' => 'No outstanding financial balance exists; use financially complete closure.']);
            }
            if ($acceptOutstanding && ! $expectedDate) {
                throw ValidationException::withMessages(['expected_resolution_date' => 'An expected resolution date is mandatory when closing with outstanding financials.']);
            }

            $snapshot['project_state_before_closure'] = $locked->only([
                'status', 'stage', 'progress_percent', 'completed_at', 'manual_status', 'manual_progress_percent',
                'manual_status_previous', 'manual_progress_previous',
            ]);
            $snapshot['content_hash'] = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $workflowId = $this->historicalWorkflowId($locked);
            $type = $acceptOutstanding ? Closure::TYPE_OUTSTANDING : Closure::TYPE_COMPLETE;
            $projectStatus = $acceptOutstanding ? Closure::TYPE_OUTSTANDING : 'closed';
            $closure = Closure::query()->create([
                'project_id' => $locked->id,
                'project_workflow_id' => $workflowId,
                'closure_type' => $type,
                'content_hash' => $snapshot['content_hash'],
                'financial_snapshot' => $snapshot,
                'reason' => $reason,
                'expected_resolution_date' => $expectedDate,
                'approved_by' => $userId,
                'closed_at' => now(),
            ]);
            $locked->forceFill([
                'status' => $projectStatus,
                'stage' => 'closed',
                'completed_at' => now(),
            ])->save();
            $this->writeAudit($locked, $userId, 'financial_closure', $acceptOutstanding ? 'Project closed with outstanding financials' : 'Project financially closed', $reason, [
                'closure_id' => $closure->id, 'closure_type' => $type, 'content_hash' => $snapshot['content_hash'],
                'totals' => $snapshot['totals'], 'expected_resolution_date' => $expectedDate,
            ]);

            return $closure;
        });
    }

    public function reopen(Project $project, int $userId, string $reason): Closure
    {
        $actor = User::query()->find($userId);
        abort_unless($actor?->canOverrideProjects(), 403);

        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Provide a reopening reason of 10 to 2000 characters.']);
        }

        return DB::transaction(function () use ($project, $userId, $reason) {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            if (! in_array($locked->status, Project::closureStatuses(), true)) {
                throw ValidationException::withMessages(['closure' => 'Only a closed project can be reopened.']);
            }

            $snapshot = $this->snapshot($locked, true);
            $closingDecision = $locked->financialClosures()
                ->whereIn('closure_type', [Closure::TYPE_COMPLETE, Closure::TYPE_OUTSTANDING, Closure::TYPE_MANUAL])
                ->latest('closed_at')->first();
            $previous = (array) data_get($closingDecision?->financial_snapshot, 'project_state_before_closure', []);
            $status = (string) ($previous['status'] ?? $locked->manual_status ?? 'in_progress');
            if (! array_key_exists($status, Project::manualStatusOptions())) $status = 'in_progress';
            $previousStage = $previous['stage'] ?? $locked->stage;
            if (in_array($previousStage, ['closed', 'closure'], true)) {
                $previousStage = $status === 'completed' ? 'completed' : 'setup';
            }
            $snapshot['reopened_from_closure_id'] = $closingDecision?->id;
            $snapshot['restored_project_state'] = $previous;
            $snapshot['content_hash'] = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            $closure = Closure::query()->create([
                'project_id' => $locked->id,
                'project_workflow_id' => $this->historicalWorkflowId($locked),
                'closure_type' => Closure::TYPE_REOPENED,
                'content_hash' => $snapshot['content_hash'],
                'financial_snapshot' => $snapshot,
                'reason' => $reason,
                'approved_by' => $userId,
                'closed_at' => now(),
            ]);
            $locked->forceFill([
                'status' => $status,
                'stage' => $previousStage,
                'progress_percent' => (int) ($previous['progress_percent'] ?? $locked->progress_percent ?? 0),
                'completed_at' => $previous['completed_at'] ?? ($status === 'completed' ? now() : null),
                'manual_status' => $previous['manual_status'] ?? $locked->manual_status,
                'manual_progress_percent' => $previous['manual_progress_percent'] ?? $locked->manual_progress_percent,
                'manual_status_previous' => $previous['manual_status_previous'] ?? $locked->manual_status_previous,
                'manual_progress_previous' => $previous['manual_progress_previous'] ?? $locked->manual_progress_previous,
            ])->save();
            $this->writeAudit($locked, $userId, 'financial_closure_reopened', 'Project closure reopened', $reason, [
                'closure_id' => $closure->id, 'content_hash' => $snapshot['content_hash'],
                'restored_status' => $status,
            ]);

            return $closure;
        });
    }

    private function historicalWorkflowId(Project $project): ?int
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('project_workflows')) return null;
        return $project->workflow()->value('id');
    }

    private function writeAudit(Project $project, int $userId, string $eventType, string $title, ?string $description, array $newValues): void
    {
        ProjectLog::query()->create([
            'project_id' => $project->id,
            'user_id' => $userId,
            'actor_type' => 'internal',
            'actor_name' => User::query()->find($userId)?->name ?: 'Internal Team',
            'event_type' => $eventType,
            'title' => $title,
            'description' => $description,
            'new_values' => $newValues,
            'is_public' => false,
        ]);
    }

    private function totals(array $rows, string $column): array
    {
        return collect($rows)->filter(fn ($row) => (float) $row[$column] >= 0.001)
            ->groupBy('currency')->map(fn ($group) => round((float) $group->sum($column), 3))->sortKeys()->all();
    }
}

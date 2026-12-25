@php
    $closureHistory = collect($closureHistory ?? []);
    $closingTypes = [
        \App\Models\ProjectFinancialClosure::TYPE_COMPLETE,
        \App\Models\ProjectFinancialClosure::TYPE_OUTSTANDING,
        \App\Models\ProjectFinancialClosure::TYPE_MANUAL,
    ];
    $latestClosingDecision = $closureHistory->first(fn ($decision) => in_array($decision->closure_type, $closingTypes, true));
    $financialKeys = ['receivables', 'payables', 'unallocated_cash', 'totals'];
    $closureSnapshotStale = false;
    if ($latestClosingDecision && $financialClosureSnapshot) {
        $savedFinancials = collect((array) $latestClosingDecision->financial_snapshot)->only($financialKeys)->all();
        $currentFinancials = collect($financialClosureSnapshot)->only($financialKeys)->all();
        $closureSnapshotStale = ! hash_equals(
            hash('sha256', json_encode($savedFinancials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            hash('sha256', json_encode($currentFinancials, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
        );
    }
    $formatClosureTotals = fn (array $totals): string =>
        collect($totals)->map(fn ($amount, $currency) => \App\Helpers\CommonHelper::amount((float) $amount, $currency))->implode(' · ') ?: 'None';
    $projectIsClosed = in_array($project->status, \App\Models\Project::closureStatuses(), true);
@endphp
<section class="master-card master-card--flat master-section project-detail-card project-financial-closure" aria-labelledby="financialClosureTitle">
    <div class="master-section-head">
        <div>
            <h2 class="master-section-title" id="financialClosureTitle">Financial closure</h2>
            <p class="master-sub">A current view of receivables, payables, advances and unapplied cash. Closing never settles or hides the underlying ledger.</p>
        </div>
    </div>

    @if ($financialClosureSnapshot)
        @if ($projectIsClosed && $latestClosingDecision?->closure_type === \App\Models\ProjectFinancialClosure::TYPE_MANUAL)
            <div class="master-alert warning"><i class="fa-solid fa-triangle-exclamation"></i><div><strong>Manually closed</strong><span>Financial obligations remain visible and active. This is not a financially complete decision.</span></div></div>
        @elseif ($projectIsClosed && $latestClosingDecision?->closure_type === \App\Models\ProjectFinancialClosure::TYPE_OUTSTANDING)
            <div class="master-alert error"><i class="fa-solid fa-triangle-exclamation"></i><div><strong>Closed with outstanding financials</strong><span>Receivables, payables and cash allocations remain active. Resolve them in their source modules; the closure decision remains in history.</span></div></div>
        @elseif ($projectIsClosed && $latestClosingDecision?->closure_type === \App\Models\ProjectFinancialClosure::TYPE_COMPLETE)
            <div class="master-alert master-alert-success"><i class="fa-solid fa-circle-check"></i><div><strong>Financially complete</strong><span>The closure snapshot is preserved in immutable history. Later source changes do not rewrite that decision.</span></div></div>
        @elseif ($projectIsClosed && ! $latestClosingDecision)
            <div class="master-alert warning"><i class="fa-solid fa-circle-info"></i><div><strong>Legacy closed status</strong><span>No immutable closure decision is linked to this status. Reopening will preserve the current source balances and create a new audit record.</span></div></div>
        @endif

        @if ($closureSnapshotStale)
            <div class="master-alert warning"><i class="fa-solid fa-rotate"></i><div><strong>Financial balances changed after the latest closure decision</strong><span>The saved invoice, bill or project-cash evidence differs from the current sources. The historical decision remains unchanged.</span></div></div>
        @endif

        <div class="master-stats project-financial-stats">
            <article class="master-stat"><div><p class="master-stat-title">Receivables</p><p class="master-stat-value">{{ $formatClosureTotals($financialClosureSnapshot['totals']['receivables']) }}</p><p class="master-sub">Client invoices still due</p></div></article>
            <article class="master-stat"><div><p class="master-stat-title">Payables</p><p class="master-stat-value">{{ $formatClosureTotals($financialClosureSnapshot['totals']['payables']) }}</p><p class="master-sub">Vendor bills still due</p></div></article>
            <article class="master-stat"><div><p class="master-stat-title">Client advances</p><p class="master-stat-value">{{ $formatClosureTotals($financialClosureSnapshot['totals']['client_advances']) }}</p><p class="master-sub">Allocated excess receipts</p></div></article>
            <article class="master-stat"><div><p class="master-stat-title">Vendor advances</p><p class="master-stat-value">{{ $formatClosureTotals($financialClosureSnapshot['totals']['vendor_advances']) }}</p><p class="master-sub">Allocated excess payments</p></div></article>
            <article class="master-stat"><div><p class="master-stat-title">Unapplied client cash</p><p class="master-stat-value">{{ $formatClosureTotals($financialClosureSnapshot['totals']['unallocated_client_cash']) }}</p><p class="master-sub">Project-attributable inward remainder</p></div></article>
            <article class="master-stat"><div><p class="master-stat-title">Unapplied vendor cash</p><p class="master-stat-value">{{ $formatClosureTotals($financialClosureSnapshot['totals']['unallocated_vendor_cash']) }}</p><p class="master-sub">Project-attributable outward remainder</p></div></article>
        </div>

        <div class="project-financial-closure-actions">
            @if (! $projectIsClosed && ! $financialClosureSnapshot['has_outstanding_financials'] && auth()->user()?->hasPermission('projects.manage'))
                <details>
                    <summary class="master-btn master-btn-primary">Close as financially complete</summary>
                    <form method="POST" action="{{ route('projects.closures.close', $project) }}" class="project-inline-form">
                        @csrf
                        <p class="master-help">The current snapshot shows no outstanding receivables, payables, advances or unapplied project cash. The server checks the live balances again when you submit.</p>
                        <label class="master-field" for="financial-close-reason">
                            <span class="master-label">Closure reason</span>
                            <textarea class="master-textarea" id="financial-close-reason" name="reason" rows="3" minlength="10" maxlength="2000" required placeholder="Record why the project is ready for financially complete closure."></textarea>
                        </label>
                        <label class="project-risk-acknowledgement"><input type="checkbox" name="closure_confirmation" value="1" required><span>I reviewed the current financial snapshot and confirm this project should be recorded as financially complete.</span></label>
                        <button class="master-btn master-btn-primary" type="submit">Confirm financially complete closure</button>
                    </form>
                </details>
            @elseif (! $projectIsClosed && $financialClosureSnapshot['has_outstanding_financials'] && auth()->user()?->canOverrideProjects())
                <details>
                    <summary class="master-btn master-btn-danger">Close with outstanding balances</summary>
                    <form method="POST" action="{{ route('projects.closures.close-outstanding', $project) }}" class="project-inline-form">
                        @csrf
                        <p class="master-help">Administrator decision required. Outstanding items remain active; closing will not settle, cancel or hide them.</p>
                        <label class="master-field" for="financial-outstanding-reason">
                            <span class="master-label">Reason and follow-up evidence</span>
                            <textarea class="master-textarea" id="financial-outstanding-reason" name="reason" rows="4" minlength="20" maxlength="2000" required placeholder="Explain why closure cannot wait, who owns resolution, and how it will be followed up."></textarea>
                        </label>
                        <label class="master-field"><span class="master-label">Expected resolution date</span><input class="master-input" type="date" name="expected_resolution_date" min="{{ now()->format('Y-m-d') }}" required></label>
                        <label class="project-risk-acknowledgement"><input type="checkbox" name="risk_acknowledgement" value="1" required><span>I confirm I accept that these balances remain live obligations and this decision does not settle, cancel or conceal them.</span></label>
                        <button class="master-btn master-btn-danger" type="submit">Confirm closure with outstanding balances</button>
                    </form>
                </details>
            @endif
            @if ($projectIsClosed && auth()->user()?->canOverrideProjects())
                <details>
                    <summary class="master-btn master-btn-light">Reopen project</summary>
                    <form method="POST" action="{{ route('projects.closures.reopen', $project) }}" class="project-inline-form">
                        @csrf
                        <label class="master-field" for="financial-reopen-reason">
                            <span class="master-label">Reason for reopening</span>
                            <textarea class="master-textarea" id="financial-reopen-reason" name="reason" rows="3" minlength="10" maxlength="2000" required placeholder="Explain why this project is being reopened."></textarea>
                        </label>
                        <label class="project-risk-acknowledgement"><input type="checkbox" name="reopen_confirmation" value="1" required><span>I confirm the project should return to active project status. Prior closure decisions and balances remain in history.</span></label>
                        <button class="master-btn master-btn-primary" type="submit">Confirm reopen with audit record</button>
                    </form>
                </details>
            @endif
        </div>

        <details class="project-financial-sources">
            <summary><span><i class="fa-solid fa-database" aria-hidden="true"></i> Current source detail and fingerprint</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
            <div class="project-financial-source-grid">
                <div><h3>Client documents</h3>@forelse($financialClosureSnapshot['receivables'] as $row)<p><strong>{{ $row['document_number'] }}</strong><span>{{ \App\Helpers\CommonHelper::amount($row['outstanding'], $row['currency']) }} due · {{ \App\Helpers\CommonHelper::amount($row['advance'], $row['currency']) }} advance · {{ $row['status'] }}</span></p>@empty<p><span>No active sales documents.</span></p>@endforelse</div>
                <div><h3>Vendor bills</h3>@forelse($financialClosureSnapshot['payables'] as $row)<p><strong>{{ $row['document_number'] }}</strong><span>{{ \App\Helpers\CommonHelper::amount($row['outstanding'], $row['currency']) }} due · {{ \App\Helpers\CommonHelper::amount($row['advance'], $row['currency']) }} advance · {{ $row['status'] }}</span></p>@empty<p><span>No active vendor bills.</span></p>@endforelse</div>
                <div><h3>Unapplied project cash</h3>@forelse($financialClosureSnapshot['unallocated_cash'] as $row)<p><strong>#{{ $row['source_id'] }} · {{ ucfirst($row['transaction_type']) }}</strong><span>{{ \App\Helpers\CommonHelper::amount($row['unallocated'], $row['currency']) }} unapplied · {{ $row['particular'] }}</span></p>@empty<p><span>No project-attributable unapplied cash.</span></p>@endforelse</div>
            </div>
            <code>SHA-256 {{ $financialClosureSnapshot['content_hash'] }}</code>
        </details>
    @else
        <div class="master-alert warning"><i class="fa-solid fa-circle-info"></i><div><strong>Financial closure snapshot unavailable</strong><span>Run the project financial-closure migration before using these controls.</span></div></div>
    @endif

    @if ($closureHistory->isNotEmpty())
        <details class="project-approval-history"><summary>Immutable closure history ({{ $closureHistory->count() }})</summary>
            @foreach ($closureHistory as $decision)
                <span><strong>{{ $decision->closure_type_label }}</strong><small>{{ $decision->closed_at?->format('d M Y, H:i') }} · {{ $decision->approver?->name ?: 'System' }} · SHA-256 {{ substr($decision->content_hash, 0, 12) }}</small>@if ($decision->reason)<em>{{ $decision->reason }}</em>@endif @if ($decision->expected_resolution_date)<small>Expected resolution {{ $decision->expected_resolution_date->format('d M Y') }}</small>@endif</span>
            @endforeach
        </details>
    @endif
</section>

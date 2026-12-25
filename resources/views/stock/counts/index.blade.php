@extends('layouts.app')
@section('title', 'Physical stock counts')
@section('page-title', 'Physical stock counts')
@push('styles')<link rel="stylesheet" href="{{ $assetVer('assets/css/stock.css') }}">@endpush
@section('page-actions-class', 'topbar-page-actions--filters')
@section('page-actions')
    <x-list-filter-actions
        form-id="stockCountFiltersForm"
        drawer="stockCountFiltersDrawer"
        :count="(int) ($status !== 'all')" />
@endsection

@section('content')
@php
    $countStatusOptions = ['all' => 'All statuses', 'draft' => 'Draft', 'submitted' => 'Awaiting review', 'posted' => 'Posted', 'cancelled' => 'Cancelled'];
    $filtersActive = $status !== 'all';
    $filterUrl = function () {
        $query = collect(request()->query())->except(['status', 'page'])
            ->reject(fn ($value) => $value === null || $value === '' || $value === 'all');

        return route('stock.counts.index', $query->all());
    };
@endphp
<div class="stock master-list">
    <header class="master-card master-header stock-header"><div><p class="stock-eyebrow">Stock reconciliation · single location</p><h1>Physical counts</h1><p class="master-sub">Review and reconcile actual quantities against the manual stock ledger.</p></div>@if(auth()->user()->hasPermission('operations.manage'))<a class="master-btn master-btn-primary" href="{{ route('stock.counts.create') }}"><i class="fa-solid fa-plus" aria-hidden="true"></i> Start physical count</a>@endif</header>
    @include('stock.partials.navigation')
    <div class="stock-alert"><strong>Independent review is required.</strong> The person who records a count cannot approve it. Stock changes after the snapshot require a recount.</div>
    @include('stock.partials.errors')
    <section class="master-card stock-section"><div class="stock-section-heading"><div><h2 class="master-section-title">Count history</h2><p class="master-sub">Drafts, submissions and decisions remain in the audit trail.</p></div></div>
        <form id="stockCountFiltersForm" method="GET" action="{{ route('stock.counts.index') }}" class="stock-filter stock-count-filter">

            <x-drawer id="stockCountFiltersDrawer" title="Filter physical counts" eyebrow="Count history" subtitle="Narrow the audit history by count status." size="medium">
                <section class="core-drawer-section">
                    <h3 class="core-drawer-section-title">Count status</h3>
                    <div class="core-drawer-fields">
                        <div class="master-field"><label class="master-label" for="stockCountStatus">Status</label><select class="master-select" id="stockCountStatus" name="status">
                            @foreach($countStatusOptions as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach
                        </select></div>
                    </div>
                </section>
                <x-slot:footer>
                    @if($filtersActive)<a class="master-btn master-btn-soft" href="{{ route('stock.counts.index') }}">Reset</a>@endif
                    <button class="master-btn master-btn-primary" type="submit">Apply filters</button>
                </x-slot:footer>
            </x-drawer>
            @if($filtersActive)
                <div class="master-list-applied">
                    <span class="master-list-applied-title">Filtered by</span>
                    <span class="master-list-applied-chip"><span class="master-list-applied-key">Status</span><span class="master-list-applied-value">{{ $countStatusOptions[$status] ?? $status }}</span><a class="master-list-applied-x" href="{{ $filterUrl() }}" aria-label="Remove the count status filter" title="Remove the count status filter">&times;</a></span>
                    <a class="master-list-applied-clear" href="{{ route('stock.counts.index') }}">Clear all filters</a>
                </div>
            @endif
        </form>
        <div class="master-table-wrap"><table class="master-table ui-mobile-cards stock-table"><thead><tr><th scope="col">Count</th><th scope="col">Counter</th><th scope="col">Items</th><th scope="col">Status</th><th scope="col">Created</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead><tbody>
            @forelse($counts as $count)<tr><td data-label="Count"><a href="{{ route('stock.counts.show', $count) }}"><strong>{{ $count->number() }}</strong></a><span class="master-sub">{{ $count->title }}</span></td><td data-label="Counter">{{ $count->counter_name }}</td><td data-label="Items">{{ $count->lines_count }}</td><td data-label="Status"><span class="stock-status stock-status--{{ $count->status }}">{{ $count->status === 'submitted' ? 'Awaiting review' : $count->label() }}</span></td><td data-label="Created">{{ $count->created_at->format('d M Y, H:i') }} {{ config('app.timezone') }}</td><td data-label="Action"><a class="master-btn master-btn-soft" href="{{ route('stock.counts.show', $count) }}">View count</a></td></tr>
            @empty<tr><td colspan="6"><div class="master-empty-state"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i><p>{{ $status === 'all' ? 'No physical counts yet.' : 'No counts in this status.' }}</p>@if($status === 'all' && auth()->user()->hasPermission('operations.manage'))<a class="master-btn master-btn-primary" href="{{ route('stock.counts.create') }}">Start a count</a>@endif</div></td></tr>@endforelse
        </tbody></table></div><x-pagination :items="$counts" />
    </section>
</div>
@endsection

@extends('layouts.app')
@section('title', 'Stock reconciliation')
@section('page-title', 'Stock reconciliation')
@push('styles')<link rel="stylesheet" href="{{ $assetVer('assets/css/stock.css') }}">@endpush
@section('content')
@php
    $archiveStatusOptions = ['active' => 'Active items', 'archived' => 'Archived items', 'all' => 'All items'];
    $stockFilterOptions = [
        'all' => 'All stock states',
        'in_stock' => 'In stock',
        'zero' => 'Zero balance',
        'expired' => 'Expired with stock',
        'expiring' => 'Expires within 30 days',
    ];
    $filtersActive = $search !== '' || $status !== 'active' || $filter !== 'all';
    $filterUrl = function (string $key) {
        $query = collect(request()->query())->except([$key, 'page'])
            ->reject(fn ($value, $name) => $value === null || $value === ''
                || ($name === 'filter' && $value === 'all')
                || ($name === 'status' && $value === 'active'));

        return route('stock.index', $query->all());
    };
@endphp
<div class="stock master-list">
    <header class="master-card master-header stock-header">
        <div><p class="stock-eyebrow">Operations · single location</p><h1>Stock reconciliation</h1><p class="master-sub">Track company-owned stock by product, variant and batch. All movements are entered manually.</p></div>
        @if(auth()->user()->hasPermission('operations.manage'))
            <div class="stock-actions"><a class="master-btn master-btn-soft" href="{{ route('stock.counts.create') }}">Start physical count</a><a class="master-btn master-btn-primary" href="{{ route('stock.items.create') }}"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add stock item</a></div>
        @endif
    </header>
    @include('stock.partials.navigation')
    <div class="stock-stats">
        <div class="master-card stock-stat"><span>Tracked items / batches</span><strong>{{ number_format($stats['items']) }}</strong></div>
        <div class="master-card stock-stat"><span>With stock on hand</span><strong>{{ number_format($stats['in_stock']) }}</strong></div>
        <div class="master-card stock-stat"><span>Expired with stock</span><strong>{{ number_format($stats['expired']) }}</strong></div>
        <div class="master-card stock-stat"><span>Counts awaiting review</span><strong>{{ number_format($stats['pending']) }}</strong></div>
    </div>
    <p class="stock-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Purchases, shipments and the product “ready stock” flag do not automatically change these balances. Quantities with different units are never combined. Expiry dates follow {{ config('app.timezone') }}.</p>
    @if($stats['archived_with_stock'])<div class="stock-alert stock-alert--warning" role="status"><strong>{{ $stats['archived_with_stock'] }} {{ \Illuminate\Support\Str::plural('item', $stats['archived_with_stock']) }} archived with stock.</strong> Their balances remain in the archive, not the active register. <a href="{{ route('stock.index', ['status' => 'archived', 'filter' => 'in_stock']) }}">View archived balances</a>.</div>@endif
    @include('stock.partials.errors')
    <section class="master-card master-card--flat stock-section">
        <div class="stock-section-heading"><div><h2 class="master-section-title">Stock register</h2><p class="master-sub">One row per product, variant and batch. Archived items retain their balances and history.</p></div></div>
        <form method="GET" action="{{ route('stock.index') }}" class="stock-filter">
            <div class="master-filter-row">
                <div class="master-search">
                    <label class="sr-only" for="stockSearch">Search stock items</label>
                    <input class="master-input" id="stockSearch" name="search" value="{{ $search }}" placeholder="Product, SKU, variant or batch">
                    <button class="master-btn master-btn-primary" type="submit">Search</button>
                </div>
                <x-filter-trigger drawer="stockFiltersDrawer" label="Filters" :count="(int) ($search !== '') + (int) ($status !== 'active') + (int) ($filter !== 'all')" />
            </div>
            <x-drawer id="stockFiltersDrawer" title="Filter stock items" eyebrow="Stock register" subtitle="Narrow the register by archive state, balance, or expiry." size="medium">
                <section class="core-drawer-section">
                    <h3 class="core-drawer-section-title">Stock</h3>
                    <div class="core-drawer-fields">
                        <div class="master-field"><label class="master-label" for="stockArchiveStatus">Archive status</label><select class="master-select" id="stockArchiveStatus" name="status">
                            @foreach($archiveStatusOptions as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach
                        </select></div>
                        <div class="master-field"><label class="master-label" for="stockFilter">Stock status</label><select class="master-select" id="stockFilter" name="filter">
                            @foreach($stockFilterOptions as $key => $label)<option value="{{ $key }}" @selected($filter === $key)>{{ $label }}</option>@endforeach
                        </select></div>
                    </div>
                </section>
                <x-slot:footer>
                    @if($filtersActive)<a class="master-btn master-btn-soft" href="{{ route('stock.index') }}">Reset</a>@endif
                    <button class="master-btn master-btn-primary" type="submit">Apply filters</button>
                </x-slot:footer>
            </x-drawer>
            @if($filtersActive)
                <div class="master-list-applied">
                    <span class="master-list-applied-title">Filtered by</span>
                    @if($search !== '')
                        <span class="master-list-applied-chip"><span class="master-list-applied-key">Search</span><span class="master-list-applied-value">{{ $search }}</span><a class="master-list-applied-x" href="{{ $filterUrl('search') }}" aria-label="Remove the search filter" title="Remove the search filter">&times;</a></span>
                    @endif
                    @if($status !== 'active')
                        <span class="master-list-applied-chip"><span class="master-list-applied-key">Archive status</span><span class="master-list-applied-value">{{ $archiveStatusOptions[$status] ?? $status }}</span><a class="master-list-applied-x" href="{{ $filterUrl('status') }}" aria-label="Remove the archive status filter" title="Remove the archive status filter">&times;</a></span>
                    @endif
                    @if($filter !== 'all')
                        <span class="master-list-applied-chip"><span class="master-list-applied-key">Stock status</span><span class="master-list-applied-value">{{ $stockFilterOptions[$filter] ?? $filter }}</span><a class="master-list-applied-x" href="{{ $filterUrl('filter') }}" aria-label="Remove the stock status filter" title="Remove the stock status filter">&times;</a></span>
                    @endif
                    <a class="master-list-applied-clear" href="{{ route('stock.index') }}">Clear all filters</a>
                </div>
            @endif
        </form>
        <div class="master-table-wrap"><table class="master-table ui-mobile-cards stock-table">
            <thead><tr><th scope="col">Product</th><th scope="col">Variant</th><th scope="col">Batch / expiry</th><th scope="col">On hand</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
            <tbody>@forelse($items as $item)
                <tr><td data-label="Product"><a href="{{ route('stock.items.show', $item) }}"><strong>{{ $item->product->name }}</strong></a><span class="master-sub">{{ $item->number() }} · {{ $item->product->product_number }}@if($item->product->sku) · {{ $item->product->sku }}@endif</span>@if($item->archived_at)<span class="stock-status stock-status--archived">Archived</span>@endif</td>
                    <td data-label="Variant">{{ $item->variant ?: 'Not specified' }}</td>
                    <td data-label="Batch / expiry">{{ $item->batch_code ?: 'No batch specified' }}<span class="master-sub">@if($item->expires_on) Expires {{ $item->expires_on->format('d M Y') }} @if($item->expiryState()) · <strong class="stock-expiry">{{ $item->expiryState() === 'expired' ? 'Expired' : 'Expiring soon' }}</strong>@endif @else No expiry recorded @endif</span></td>
                    <td data-label="On hand" class="stock-number"><strong>{{ $item->quantity_on_hand }}</strong> {{ $item->unit }}</td>
                    <td data-label="Action"><div class="stock-row-actions"><a class="master-btn master-btn-soft" href="{{ route('stock.items.show', $item) }}">View ledger</a>@if(auth()->user()->hasPermission('operations.manage')) @if($item->archived_at)<a class="master-btn master-btn-soft" href="{{ route('stock.items.show', $item) }}#stockRestore">Restore</a>@else<a class="master-btn master-btn-soft" href="{{ route('stock.items.edit', $item) }}">Edit</a><a class="master-btn master-btn-soft" href="{{ route('stock.items.show', $item) }}#stockArchive">Delete</a>@endif @endif</div></td></tr>
            @empty<tr><td colspan="5"><div class="master-empty-state"><i class="fa-solid fa-box-open" aria-hidden="true"></i><p>{{ $search !== '' || $filter !== 'all' ? 'No stock items match these filters.' : ($status === 'archived' ? 'No archived stock items.' : ($status === 'all' ? 'No stock items have been recorded yet.' : 'No active stock items.')) }}</p>@if(auth()->user()->hasPermission('operations.manage') && $status !== 'archived' && $search === '' && $filter === 'all')<a class="master-btn master-btn-primary" href="{{ route('stock.items.create') }}">Add the first item</a>@endif</div></td></tr>@endforelse</tbody>
        </table></div>
        <x-pagination :items="$items" />
    </section>
</div>
@endsection

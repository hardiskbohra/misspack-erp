@extends('layouts.app')

@php
    $moduleIndexRoute = $invoiceModule ? $invoiceModule['route'].'.index' : 'sales-invoices.index';
    $moduleCreateRoute = $invoiceModule ? $invoiceModule['route'].'.create' : null;
    $moduleExportQuery = request()->query();
    if ($invoiceModule) {
        $moduleExportQuery['invoice_type'] = $invoiceModule['type'];
    }
    $moduleRoutePrefixes = collect($invoiceModules)->mapWithKeys(fn ($module) => [$module['type'] => $module['route']])->all();
    $invoiceRoute = fn ($record, string $action) => route(($moduleRoutePrefixes[$record->invoice_type] ?? 'sales-invoices').'.'.$action, $record);
@endphp

@section('title', $invoiceModule['title'] ?? 'Invoices')
@section('page-title', $invoiceModule['title'] ?? 'Invoices')

{{-- The module's primary action lives in the header, so it stays reachable
     however far the list scrolls — the same place the cashflow ledger keeps
     its own. --}}
@section('page-actions-class', 'topbar-page-actions--filters')
@section('page-actions')
    <x-list-filter-actions
        form-id="invoiceFiltersForm"
        drawer="invoiceFiltersDrawer"
        :count="count($appliedChips)"
        search-name="search"
        :search-value="$search"
        search-placeholder="Search invoice, client, GSTIN, PO..."
        search-label="Search invoices" />
    @if ($invoiceModule)
        <a class="master-btn master-btn-primary" href="{{ route($moduleCreateRoute) }}">+ New {{ $invoiceModule['singular'] }}</a>
    @else
        <a class="master-btn master-btn-primary" href="{{ route('sales-invoices.create', ['type' => 'tax']) }}">+ New Tax Invoice</a>
        <a class="master-btn master-btn-soft" href="{{ route('sales-invoices.create', ['type' => 'proforma']) }}">New Proforma</a>
        <a class="master-btn master-btn-soft" href="{{ route('sales-invoices.create', ['type' => 'cash']) }}">New Cash Invoice</a>
    @endif
    <a class="master-btn master-btn-ghost desktop-only" href="{{ route('sales-invoices.export', $moduleExportQuery) }}">Export CSV</a>
@endsection

@section('content')
@push('styles')
    <link rel="stylesheet" href="{{ $assetVer('assets/css/sales-invoices.css') }}">
@endpush

@php
    /* The applied strip is built from the same list of dimensions that filtered
       the query, so a filter that arrived by link — a URL, a client
       record — is always visible and always removable. */
    $filtersActive = $appliedChips !== [];

    /* Removing an applied filter drops its query keys — one for a filter, both
       ends for a period. The service owns that mapping for the list and CSV. */
    $chipUrl = function (array $keys) use ($moduleIndexRoute, $invoiceModule) {
        $removed = array_merge($keys, ['page']);
        if ($invoiceModule) $removed[] = 'invoice_type';
        $keep = collect(request()->except($removed))
            ->reject(fn ($value) => $value === null || $value === '' || $value === 'all');

        return route($moduleIndexRoute, $keep->all());
    };
@endphp

<div class="si-index master-list">
    @if ($invoiceModule)
        <section class="master-card master-card--flat si-module-banner" data-module-type="{{ $invoiceModule['type'] }}"
            aria-labelledby="invoiceModuleTitle">
            <div class="si-module-banner__identity">
                <span class="si-module-banner__icon" aria-hidden="true"><i class="{{ $invoiceModule['icon'] }}"></i></span>
                <div>
                    <p class="si-module-banner__eyebrow">Sales documents</p>
                    <h1 class="si-module-banner__title" id="invoiceModuleTitle">{{ $invoiceModule['title'] }}</h1>
                    <p class="si-module-banner__copy">{{ $invoiceModule['description'] }}</p>
                </div>
            </div>
            <nav class="si-module-switcher" aria-label="Invoice modules">
                @foreach ($invoiceModules as $module)
                    <a href="{{ route($module['route'].'.index') }}"
                        class="{{ $module['type'] === $invoiceModule['type'] ? 'is-active' : '' }}"
                        @if ($module['type'] === $invoiceModule['type']) aria-current="page" @endif>
                        <i class="{{ $module['icon'] }}" aria-hidden="true"></i><span>{{ $module['nav'] }}</span>
                    </a>
                @endforeach
            </nav>
        </section>
    @endif

    @if ($invoiceModule)
        <div class="master-stats">
            <div class="master-stat master-stat--flat blue">
                <span class="icon">#</span>
                <div>
                    <p class="master-stat-title">Matching documents</p>
                    <p class="master-stat-value">{{ number_format($invoices->total()) }}</p>
                    <p class="master-sub">{{ $invoiceModule['title'] }} in this view</p>
                </div>
            </div>
            <div class="master-stat master-stat--flat purple">
                <span class="icon">₹</span>
                <div>
                    <p class="master-stat-title">{{ $invoiceModule['valueLabel'] }}</p>
                    <p class="master-stat-value">{{ \App\Helpers\CommonHelper::indianCurrency($stats[$invoiceModule['valueKey']]) }}</p>
                    <span class="tooltip-text">{{ $invoiceModule['type'] === 'proforma'
                        ? 'Open proforma value, excluding cancelled and fully converted claims. Cash and tax conversions remain available on each proforma record.'
                        : 'Value of active invoices in this module, excluding cancelled documents.' }}</span>
                </div>
            </div>
            <div class="master-stat master-stat--flat teal">
                <span class="icon">↙</span>
                <div>
                    <p class="master-stat-title">Received</p>
                    <p class="master-stat-value">{{ \App\Helpers\CommonHelper::indianCurrency($stats['received']) }}</p>
                    <span class="tooltip-text">Opening receipts plus money allocated from the cashflow ledger to these {{ strtolower($invoiceModule['title']) }}.</span>
                </div>
            </div>
            <div class="master-stat master-stat--flat orange">
                <span class="icon">=</span>
                <div>
                    <p class="master-stat-title">Outstanding</p>
                    <p class="master-stat-value">{{ \App\Helpers\CommonHelper::indianCurrency($stats['outstanding']) }}</p>
                    <span class="tooltip-text">The remaining payable for this document type after receipts and invoice adjustments.</span>
                </div>
            </div>
            <div class="master-stat master-stat--flat purple">
                <span class="icon">✎</span>
                <div>
                    <p class="master-stat-title">Drafts</p>
                    <p class="master-stat-value">{{ $stats['drafts'] }}</p>
                    <p class="master-sub">{{ strtolower($invoiceModule['title']) }} not sent yet</p>
                </div>
            </div>
        </div>
    @else
    {{-- The figures: what the filtered rows add up to, and the one number that
       is deliberately not filtered (the drafts waiting to be sent). Every
       figure is the model's money rule asked of the whole filtered set in one
       aggregate — never a sum of what happens to be on this page. --}}
    <div class="master-stats">
        <div class="master-stat master-stat--flat blue tooltip-container">
            <span class="icon">₹</span>
            <div>
                <p class="master-stat-title">Sales (filtered)</p>
                <p class="master-stat-value">{{ \App\Helpers\CommonHelper::indianCurrency($stats['sales']) }}</p>
                <span class="tooltip-text">The tax invoices matching the filters, drafts included, cancellations aside. A proforma is never sales — it becomes this the moment a tax invoice is raised from it.</span>
            </div>
        </div>
        <div class="master-stat master-stat--flat purple tooltip-container">
            <span class="icon">↗</span>
            <div>
                <p class="master-stat-title">Potential revenue (filtered)</p>
                <p class="master-stat-value">{{ \App\Helpers\CommonHelper::indianCurrency($stats['potential']) }}</p>
                <span class="tooltip-text">Proformas matching the filters that no tax invoice has been raised from yet — the money asked for, not the money sold. A converted proforma leaves this figure for Sales; it is never in both.</span>
            </div>
        </div>
        <div class="master-stat master-stat--flat teal tooltip-container">
            <span class="icon">↙</span>
            <div>
                <p class="master-stat-title">Received (filtered)</p>
                <p class="master-stat-value">{{ \App\Helpers\CommonHelper::indianCurrency($stats['received']) }}</p>
                <span class="tooltip-text">Money in: each standing invoice's own opening figure plus every receipt filed against it in the cashflow ledger.</span>
            </div>
        </div>
        <div class="master-stat master-stat--flat orange tooltip-container">
            <span class="icon">=</span>
            <div>
                <p class="master-stat-title">Outstanding (filtered)</p>
                <p class="master-stat-value">{{ \App\Helpers\CommonHelper::indianCurrency($stats['outstanding']) }}</p>
                <span class="tooltip-text">The Balance column, added up: what each standing document still owes, drafts included — the tax invoice a conversion creates starts as a draft with the advance already on it. Only a cancelled document is left out.</span>
            </div>
        </div>
        <div class="master-stat master-stat--flat purple tooltip-container">
            <span class="icon">✎</span>
            <div>
                <p class="master-stat-title">Drafts</p>
                <p class="master-stat-value">{{ $stats['drafts'] }}</p>
                <p class="master-sub">{{ \Illuminate\Support\Str::plural('invoice', $stats['drafts']) }} not sent yet</p>
                <span class="tooltip-text">Across the module, not just this filtered set. Use the Status filter to narrow the list to drafts.</span>
            </div>
        </div>
    </div>
    @endif

    <div class="master-card master-card--flat list-topbar-filter-card {{ $filtersActive ? '' : 'list-topbar-filter-card--empty' }}">

        <form id="invoiceFiltersForm" method="GET" action="{{ route($moduleIndexRoute) }}">


            <x-drawer id="invoiceFiltersDrawer" title="Filter {{ $invoiceModule['title'] ?? 'invoices' }}" eyebrow="{{ $invoiceModule['title'] ?? 'Invoice' }} filters"
                subtitle="{{ $invoiceModule ? 'Refine this document list by client, project, collection state, or date.' : 'Refine the invoice list by type, customer, collection state, or date.' }}" size="medium">
                <section class="core-drawer-section">
                    <h3 class="core-drawer-section-title">{{ $invoiceModule ? $invoiceModule['singular'] : 'Invoice' }}</h3>
                    <div class="si-filter-grid">
                        @unless ($invoiceModule)
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterInvoiceType">Invoice type</label>
                            <select class="master-select" name="invoice_type" id="siFilterInvoiceType" aria-label="Filter by type">
                                <option value="all">All types</option>
                                @foreach($typeOptions as $key => $label)
                                    <option value="{{ $key }}" @selected($type === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @endunless
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterStatus">Status</label>
                            <select class="master-select" name="status" id="siFilterStatus" aria-label="Filter by status">
                                <option value="all">All statuses</option>
                                @foreach($statusOptions as $key => $label)
                                    <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterDateFrom">Invoiced from</label>
                            <input class="master-input" type="date" name="date_from" id="siFilterDateFrom"
                                value="{{ $dateFrom }}" aria-label="Invoiced from">
                        </div>
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterDateTo">Invoiced to</label>
                            <input class="master-input" type="date" name="date_to" id="siFilterDateTo"
                                value="{{ $dateTo }}" aria-label="Invoiced to">
                        </div>
                    </div>
                </section>

                <section class="core-drawer-section">
                    <h3 class="core-drawer-section-title">Customer &amp; project</h3>
                    <div class="si-filter-grid">
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterClient">Client</label>
                            <select class="master-select" name="client_id" id="siFilterClient" aria-label="Filter by client">
                                <option value="all">All clients</option>
                                @foreach($clients as $client)
                                    <option value="{{ $client->id }}" @selected((string) $clientId === (string) $client->id)>{{ $client->company_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterProject">Project</label>
                            <select class="master-select" name="project_id" id="siFilterProject" aria-label="Filter by project">
                                <option value="all">All projects</option>
                                @foreach($projects as $project)
                                    <option value="{{ $project->id }}" @selected((string) $projectId === (string) $project->id)>{{ $project->project_number }} - {{ $project->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </section>

                <section class="core-drawer-section">
                    <h3 class="core-drawer-section-title">Collections</h3>
                    <div class="si-filter-grid">
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterPayment">Payment state</label>
                            <select class="master-select" name="payment" id="siFilterPayment" aria-label="Filter by what has been received">
                                <option value="all">Any payment state</option>
                                @foreach($paymentLabels as $key => $label)
                                    <option value="{{ $key }}" @selected($payment === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterChase">Collection focus</label>
                            <select class="master-select" name="chase" id="siFilterChase" aria-label="Filter by what to chase">
                                <option value="all">Nothing to chase</option>
                                @foreach($chaseLabels as $chaseKey => $chaseLabel)
                                    <option value="{{ $chaseKey }}" @selected($chase === $chaseKey)>{{ $chaseLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="si-filter-field">
                            <label class="master-label" for="siFilterAgeing">Ageing</label>
                            <select class="master-select" name="ageing" id="siFilterAgeing" aria-label="Filter by how late">
                                <option value="all">Any age</option>
                                <option value="overdue" @selected($ageing === 'overdue')>Late (all of it)</option>
                                @foreach($ageingBuckets as $key => $label)
                                    <option value="{{ $key }}" @selected($ageing === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </section>

                <x-slot:footer>
                    @if ($filtersActive)
                        <a class="master-btn master-btn-soft" href="{{ route($moduleIndexRoute) }}">Reset</a>
                    @endif
                    <button class="master-btn master-btn-primary" type="submit">
                        <i class="fa-solid fa-filter" aria-hidden="true"></i> Apply filters
                    </button>
                </x-slot:footer>
            </x-drawer>

            @if ($filtersActive)
                <div class="master-list-applied">
                    <span class="master-list-applied-title">Filtered by</span>

                    @foreach ($appliedChips as $chip)
                        <span class="master-list-applied-chip">
                            <span class="master-list-applied-key">{{ $chip['label'] }}</span>
                            <span class="master-list-applied-value">{{ $chip['value'] }}</span>
                            <a class="master-list-applied-x" href="{{ $chipUrl($chip['query']) }}"
                                aria-label="Remove the {{ strtolower($chip['label']) }} filter"
                                title="Remove the {{ strtolower($chip['label']) }} filter">&times;</a>
                        </span>
                    @endforeach

                    <a class="master-list-applied-clear" href="{{ route($moduleIndexRoute) }}">Clear all filters</a>
                </div>
            @endif
        </form>
    </div>

    <div class="master-card master-table-card master-card--flat">
        <div class="master-list-toolbar">
            <p class="master-list-hint"
                title="Newest invoice date on top. The balance is the invoice's opening figure plus every receipt filed against it in the ledger.">
                Newest first &middot; balance is what the ledger says
            </p>

            <div class="master-list-toolbar-actions">
                <a class="master-btn master-btn-ghost master-btn-sm" href="{{ route('sales-invoices.export', $moduleExportQuery) }}">
                    <i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV
                </a>
                @if (! $invoiceModule || $invoiceModule['type'] !== 'cash')
                    <a class="master-btn master-btn-ghost master-btn-sm desktop-only"
                        href="{{ route('sales-invoices.gstExport', $moduleExportQuery) }}">
                        <i class="fas fa-percent" aria-hidden="true"></i> GST summary
                    </a>
                @endif

            </div>

            {{-- This form has its own toolbar row. The table checkboxes point to
                 it by id; wrapping the table would nest each row menu's forms. --}}
            <form id="bulkForm" method="POST" action="{{ route('sales-invoices.bulk') }}"
                class="master-list-bulk" data-bulk-bar hidden>
                @csrf
                <span class="master-list-bulk-count" data-bulk-count>0 selected</span>
                <select class="master-select" name="action" aria-label="Action for the selected invoices">
                    @foreach ($bulkActions as $actionKey => $actionLabel)
                        <option value="{{ $actionKey }}">{{ $actionLabel }}</option>
                    @endforeach
                </select>
                <button class="master-btn master-btn-primary master-btn-sm" type="submit">Apply</button>
                <a class="master-btn master-btn-soft master-btn-sm" data-bulk-export
                    href="{{ route('sales-invoices.export', $moduleExportQuery) }}">
                    <i class="fas fa-file-csv" aria-hidden="true"></i> Export selected
                </a>
                @if (! $invoiceModule || $invoiceModule['type'] !== 'cash')
                    <a class="master-btn master-btn-soft master-btn-sm" data-bulk-gst
                        href="{{ route('sales-invoices.gstExport', $moduleExportQuery) }}">
                        <i class="fas fa-percent" aria-hidden="true"></i> GST summary
                    </a>
                @endif
                <button class="master-btn master-btn-light master-btn-sm" type="button" data-bulk-clear>Clear</button>
            </form>
        </div>

        <div class="master-table-wrap">
            <table class="master-table si-table">
                {{-- The ten columns, in the order the headings are written: the
                     pick box, the invoice (number, chips, date), the client, the
                     project, the three money columns, the due date, the state
                     chips and the one action. The widths live in the sheet, next
                     to the other rules about this table's geometry. --}}
                <colgroup>
                    <col class="si-col-pick">
                    <col class="si-col-invoice">
                    <col class="si-col-client">
                    <col class="si-col-project">
                    <col class="si-col-total">
                    <col class="si-col-received">
                    <col class="si-col-balance">
                    <col class="si-col-due">
                    <col class="si-col-state">
                    <col class="si-col-action">
                </colgroup>
                <thead>
                    <tr>
                        <th scope="col" class="master-list-pick ui-mobile-secondary">
                            <input type="checkbox" data-bulk-all aria-label="Select every invoice on this page">
                        </th>
                        <th scope="col">Invoice</th>
                        <th scope="col">Client</th>
                        <th scope="col" class="ui-mobile-secondary">Project</th>
                        <th scope="col" class="is-num">Total</th>
                        <th scope="col" class="is-num ui-mobile-secondary">Received</th>
                        <th scope="col" class="is-num">Balance</th>
                        <th scope="col">Due</th>
                        <th scope="col">State</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($invoices as $invoice)
                        @php
                            /* Every one of these is the model's rule, not the
                               view's arithmetic: the list, the record page, the
                               figures and the CSV cannot disagree. */
                            $received = $invoice->receivedAmount();
                            $balance = $invoice->balanceDue();
                            $stateKey = $invoice->stateKey();
                            $daysLate = $invoice->daysOverdue();
                        @endphp
                        <tr data-href="{{ $invoiceRoute($invoice, 'show') }}">
                            <td data-label="Pick" class="master-list-pick ui-mobile-secondary">
                                <input type="checkbox" name="ids[]" value="{{ $invoice->id }}" form="bulkForm"
                                    data-bulk-pick aria-label="Select {{ $invoice->invoice_number }}">
                            </td>
                            <td data-label="Invoice">
                                <a class="si-number" href="{{ $invoiceRoute($invoice, 'show') }}">{{ $invoice->invoice_number }}</a>
                                <span class="si-invoice-chips">
                                    @unless ($invoiceModule)
                                        <span class="si-type type-{{ $invoice->invoice_type }}">{{ $invoice->typeLabel() }}</span>
                                    @endunless
                                    @if ($invoice->po_number)
                                        <span class="master-chip">PO {{ $invoice->po_number }}</span>
                                    @endif
                                </span>
                                @if ($invoice->invoice_date)
                                    <span class="master-sub si-date">{{ $invoice->invoice_date->format('d M Y') }}</span>
                                @endif
                            </td>
                            <td data-label="Client">
                                <span class="si-client">{{ $invoice->client_company_name ?: 'No client' }}</span>
                                <span class="master-sub ui-mobile-secondary">@if (!$invoice->isCash()){{ $invoice->client_gstin ?: 'No GSTIN on file' }}@endif</span>
                            </td>
                            <td data-label="Project" class="ui-mobile-secondary">
                                @if ($invoice->project?->project_number)
                                    {{ $invoice->project->project_number }}
                                    <span class="master-sub">{{ $invoice->project->name ?: 'Unnamed project' }}</span>
                                @else
                                    <span class="master-empty-value">No project mapped</span>
                                @endif
                            </td>
                            <td data-label="Total" class="is-num">
                                <strong>{{ \App\Helpers\CommonHelper::amount($invoice->receivableTotal(), $invoice->currency) }}</strong>
                                <span class="master-sub">
                                    {{ $invoice->items->count() }} {{ \Illuminate\Support\Str::plural('item', $invoice->items->count()) }}
                                </span>
                            </td>
                            <td data-label="Received" class="is-num ui-mobile-secondary">
                                <strong>{{ \App\Helpers\CommonHelper::amount($received, $invoice->currency) }}</strong>
                                <span class="master-sub">
                                    @php($receiptCount = (int) $invoice->payments_count + (int) ($invoice->cashflow_allocations_count ?? 0))
                                    @if ($receiptCount > 0)
                                        {{ $receiptCount }} {{ \Illuminate\Support\Str::plural('receipt', $receiptCount) }}
                                    @else
                                        {{ $invoice->amount_paid > 0 ? 'Opening figure' : 'Nothing recorded' }}
                                    @endif
                                </span>
                            </td>
                            <td data-label="Balance" class="is-num">
                                @if ($invoice->isSuperseded())
                                    <span class="master-sub">Moved to {{ $invoice->convertedInvoice?->invoice_number }}</span>
                                @else
                                    <strong class="si-balance {{ $balance > 0 ? ($invoice->isOverdue() ? 'is-due' : '') : 'is-clear' }}">
                                        {{ \App\Helpers\CommonHelper::amount($balance, $invoice->currency) }}
                                    </strong>
                                @endif
                            </td>
                            <td data-label="Due">
                                @if ($invoice->due_date)
                                    <span class="si-date">{{ $invoice->due_date->format('d M Y') }}</span>
                                @else
                                    <span class="master-empty-value">No due date</span>
                                @endif
                                @if ($daysLate > 0)
                                    <span class="master-sub">{{ $daysLate }} {{ \Illuminate\Support\Str::plural('day', $daysLate) }} late</span>
                                @elseif ($invoice->due_date && $balance > 0)
                                    <span class="master-sub">Not late yet</span>
                                @endif
                            </td>
                            <td data-label="State">
                                <span class="si-status status-{{ $stateKey }}">{{ $invoice->stateLabel() }}</span>
                                @if ($invoice->isSuperseded())
                                    <a class="master-sub si-converted-link"
                                        href="{{ $invoiceRoute($invoice->convertedInvoice, 'show') }}">Became
                                        {{ $invoice->convertedInvoice?->invoice_number }}</a>
                                @endif
                                <span class="master-sub">
                                    <span class="si-portal {{ $invoice->show_client_portal ? 'is-public' : 'is-private' }}">
                                        {{ $invoice->show_client_portal ? 'In portal' : 'Not in portal' }}
                                    </span>
                                </span>
                            </td>
                            <td data-label="Action">
                                <div class="master-row-actions">
                                    <div class="master-dropdown">
                                        <button type="button" class="master-dropdown-toggle"
                                            aria-label="Actions for {{ $invoice->invoice_number }}"
                                            aria-haspopup="true" aria-expanded="false">
                                            <i class="fas fa-ellipsis-v" aria-hidden="true"></i>
                                        </button>

                                        <div class="master-dropdown-menu">
                                            <a href="{{ $invoiceRoute($invoice, 'show') }}">
                                                <i class="fas fa-eye" aria-hidden="true"></i> View invoice
                                            </a>
                                            <a href="{{ $invoiceRoute($invoice, 'edit') }}">
                                                <i class="fas fa-pen" aria-hidden="true"></i> Edit
                                            </a>
                                            @if ($balance > 0)
                                                {{-- The receipt goes into the ledger, where the
                                                     bank line is reconciled — not into a
                                                     second number on the invoice. --}}
                                                <button type="button" data-open-payment
                                                    data-invoice-id="{{ $invoice->id }}"
                                                    data-invoice-number="{{ $invoice->invoice_number }}"
                                                    data-invoice-amount="{{ number_format($balance, 3, '.', '') }}"
                                                    data-invoice-balance="{{ \App\Helpers\CommonHelper::amount($balance, $invoice->currency) }}"
                                                    data-invoice-client="{{ $invoice->client_company_name ?: 'Client not recorded' }}"
                                                    data-invoice-currency="{{ $invoice->currency ?: 'INR' }}">
                                                    <i class="fas fa-indian-rupee-sign" aria-hidden="true"></i> Record payment
                                                </button>
                                            @endif
                                            <button type="button" data-open-email
                                                data-invoice-id="{{ $invoice->id }}"
                                                data-invoice-number="{{ $invoice->invoice_number }}">
                                                <i class="fas fa-paper-plane" aria-hidden="true"></i> Email to client
                                            </button>
                                            <button type="button" data-open-reminder
                                                data-invoice-id="{{ $invoice->id }}"
                                                data-invoice-number="{{ $invoice->invoice_number }}"
                                                data-invoice-message="{{ $invoice->reminderMessage() }}">
                                                <i class="fas fa-bell" aria-hidden="true"></i> Log reminder
                                            </button>
                                            <button type="button" data-copy-text="{{ $invoice->reminderMessage() }}">
                                                <i class="fas fa-comment-dots" aria-hidden="true"></i> Copy reminder text
                                            </button>
                                            <a href="{{ route('sales-invoices.print', $invoice) }}" target="_blank">
                                                <i class="fas fa-print" aria-hidden="true"></i> Print
                                            </a>
                                            <button type="button" data-copy-link="{{ \App\Services\PublicShareLinks::url($invoice) }}">
                                                <i class="fas fa-link" aria-hidden="true"></i> Copy client link
                                            </button>
                                            @if ($invoice->status === 'draft')
                                                <form method="POST" action="{{ route('sales-invoices.markSent', $invoice) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <button type="submit">
                                                        <i class="fas fa-paper-plane" aria-hidden="true"></i> Mark sent
                                                    </button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('sales-invoices.portal', $invoice) }}">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit">
                                                    <i class="fas fa-toggle-{{ $invoice->show_client_portal ? 'on' : 'off' }}" aria-hidden="true"></i>
                                                    {{ $invoice->show_client_portal ? 'Hide from portal' : 'Show in portal' }}
                                                </button>
                                            </form>
                                            @if ($invoice->invoice_type === 'proforma' && ! $invoice->converted_invoice_id && ! $invoice->isSuperseded())
                                                <form method="POST" action="{{ route('sales-invoices.convert', $invoice) }}"
                                                    data-confirm="Create a tax invoice from {{ $invoice->invoice_number }}? The advance and every receipt on it will move to the new tax invoice."
                                                    data-confirm-text="Yes" data-confirm-danger="false">
                                                    @csrf
                                                    <button type="submit">
                                                        <i class="fas fa-file-invoice" aria-hidden="true"></i> Convert to tax invoice
                                                    </button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('sales-invoices.duplicate', $invoice) }}">
                                                @csrf
                                                <button type="submit">
                                                    <i class="fas fa-copy" aria-hidden="true"></i> Duplicate as draft
                                                </button>
                                            </form>
                                            <form method="POST" action="{{ route('sales-invoices.destroy', $invoice) }}"
                                                data-confirm="{{ $invoice->deleteConfirmation() }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="danger">
                                                    <i class="fas fa-trash" aria-hidden="true"></i> Delete
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10">
                                <div class="master-list-empty">
                                    <span class="master-list-empty-icon" aria-hidden="true">₹</span>
                                    <p class="master-list-empty-title">
                                        {{ $filtersActive ? 'No documents match these filters' : ($invoiceModule ? 'No '.$invoiceModule['title'].' yet' : 'No invoices yet') }}
                                    </p>
                                    <p class="master-list-empty-text">
                                        {{ $filtersActive
                                            ? 'Adjust the search or filters above to widen this module list.'
                                            : ($invoiceModule ? $invoiceModule['description'] : 'Raise a proforma to ask for the money, or a tax invoice once it is agreed.') }}
                                    </p>
                                    <div class="master-list-empty-actions">
                                        @if ($filtersActive)
                                            <a class="master-btn master-btn-soft" href="{{ route($moduleIndexRoute) }}">Clear filters</a>
                                        @endif
                                        @if ($invoiceModule)
                                            <a class="master-btn master-btn-primary" href="{{ route($moduleCreateRoute) }}">+ New {{ $invoiceModule['singular'] }}</a>
                                        @else
                                            <a class="master-btn master-btn-primary" href="{{ route('sales-invoices.create', ['type' => 'tax']) }}">+ New Tax Invoice</a>
                                        @endif
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($invoices->isNotEmpty())
                    <tfoot class="ui-mobile-secondary">
                        <tr class="master-list-total">
                            <td colspan="4">
                                <strong>Total — {{ $invoices->count() }} {{ \Illuminate\Support\Str::plural($invoiceModule['singular'] ?? 'invoice', $invoices->count()) }} shown</strong>
                                <span class="master-sub">{{ $invoiceModule ? 'Filtered totals cover every page' : 'Filtered totals cover every page · a converted proforma counts once' }}</span>
                            </td>
                            <td class="is-num">
                                <strong>{{ \App\Helpers\CommonHelper::indianCurrency($pageTotals['counted']) }}</strong>
                                <span class="master-sub">{{ $invoiceModule['valueLabel'] ?? 'Sales + potential' }}</span>
                            </td>
                            <td class="is-num">
                                <strong>{{ \App\Helpers\CommonHelper::indianCurrency($pageTotals['received']) }}</strong>
                                <span class="master-sub">Received · all pages</span>
                            </td>
                            <td class="is-num">
                                <strong>{{ \App\Helpers\CommonHelper::indianCurrency($pageTotals['outstanding']) }}</strong>
                                <span class="master-sub">Outstanding · all pages</span>
                            </td>
                            <td colspan="3"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        <x-pagination :items="$invoices" />
    </div>

    @include('sales_invoices.partials.payment-modal')
    @include('sales_invoices.partials.reminder-modal')
    @include('sales_invoices.partials.email-modal')
    @foreach ($invoices as $invoice)
        <script type="application/json" data-email-payload="{{ $invoice->id }}">@json($invoice->emailDefaults())</script>
    @endforeach
</div>
@endsection

@push('scripts')
    <script src="{{ $assetVer('assets/js/sales-invoices.js') }}"></script>
@endpush

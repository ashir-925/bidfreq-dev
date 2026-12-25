@extends('admin.layout.app')
@section('title', ($allEstimates ? 'All Estimates' : 'Estimate Queue').' · BidFreq')
@section('workspace', 'enabled')
@php($listView = $allEstimates ? ['view' => 'all'] : [])

@section('content')
<main class="app-content estimate-list-page workspace-page">
    <nav class="breadcrumbs" aria-label="Breadcrumb"><a href="{{ route('admin.dashboard') }}">Console</a><span class="breadcrumbs__sep">/</span><span>{{ $allEstimates ? 'All Estimates' : 'Estimate Queue' }}</span></nav>
    <header class="page-header">
        <div class="page-header__text"><h1 class="page-header__title">{{ $allEstimates ? 'All Estimates' : 'Estimate Queue' }}</h1>
            <p class="page-header__subtitle">{{ $allEstimates ? 'Browse estimate requests in every status.' : 'Review requests that need staff action, in priority order.' }}</p></div>

        <nav class="workspace-links" aria-label="Estimate inbox">
            <a class="btn {{ $allEstimates ? 'btn--secondary' : 'btn--primary' }} btn--sm" href="{{ route('admin.estimates') }}" @unless($allEstimates) aria-current="page" @endunless>Estimate queue</a>
            <a class="btn {{ $allEstimates ? 'btn--primary' : 'btn--secondary' }} btn--sm" href="{{ route('admin.estimates', ['view' => 'all']) }}" @if($allEstimates) aria-current="page" @endif>All estimates</a>
        </nav>
    </header>
    @php($statuses = collect(['' => $allEstimates ? 'All estimates' : 'All queued', 'ai_pending' => 'AI drafting', 'ai_retrying' => 'AI retrying', 'draft' => 'Awaiting verification', 'ai_failed' => 'AI failed', 'needs_info' => 'Needs more information', 'declined' => 'Declined', 'under_review' => 'In review', 'approved' => 'Awaiting customer', 'revision_requested' => 'Revision', 'customer_approved' => 'Approved', 'customer_rejected' => 'Rejected', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'])->when(! $allEstimates, fn ($labels) => $labels->only(['', ...\App\Models\RepairRequest::ADMIN_ACTION_STATUSES])))
    <section class="status-strip workspace-status" aria-label="Filter by status">
        @foreach ($statuses->only(['', 'draft', 'under_review', $allEstimates ? 'approved' : 'revision_requested', 'ai_failed']) as $status => $label)
            @php($count = match ($status) { '' => $counts->sum(), default => $counts->get($status, 0) })
            <a href="{{ route('admin.estimates', array_replace($listView, $filters, ['status' => $status ?: null])) }}" class="status-tile @if (($filters['status'] ?? '') === $status) is-active @endif" @if (($filters['status'] ?? '') === $status) aria-current="true" @endif>
                <span class="status-tile__dot {{ match ($status) { 'ai_pending','ai_retrying' => 'dot--ai', 'approved' => 'dot--awaiting', 'revision_requested','needs_info' => 'dot--revision', 'customer_approved','completed' => 'dot--approved', 'declined','ai_failed','customer_rejected' => 'dot--declined', default => 'dot--review' } }}"></span>
                <div class="status-tile__body"><div class="status-tile__label">{{ $label }}</div><div class="status-tile__value">{{ $count }}</div></div>
            </a>
        @endforeach
    </section>
    <form class="filter-bar workspace-filters" method="GET" action="{{ route('admin.estimates') }}" id="estimateFilters">
    @if ($allEstimates)<input type="hidden" name="view" value="all">@endif
    <div class="filter-bar__search"><label class="filter-bar__label" for="tableSearch">Search estimates</label><div class="input-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input class="input" type="search" id="tableSearch" name="property" maxlength="100" aria-label="Search estimates" placeholder="Search by ID, address, customer, ZIP…" value="{{ $filters['property'] ?? '' }}">
    </div></div>
    <div class="filter-bar__group"><label class="filter-bar__label" for="statusFilter">Status</label>
        <select id="statusFilter" name="status">
            @foreach ($statuses as $key => $label)
                <option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="filter-bar__group"><label class="filter-bar__label" for="tradeFilter">Trade</label>
        <select id="tradeFilter" name="trade"><option value="">All trades</option>
            @foreach (\App\Models\RepairRequest::TRADES as $trade)
                <option value="{{ $trade }}" @selected(($filters['trade'] ?? '') === $trade)>{{ $trade }}</option>
            @endforeach
        </select>
    </div>
    <div class="filter-bar__group"><label class="filter-bar__label" for="priorityFilter">Priority</label>
        <select id="priorityFilter" name="priority"><option value="">Any priority</option>
            <option value="high-or-urgent" @selected(($filters['priority'] ?? '') === 'high-or-urgent')>High or urgent</option>
            @foreach (\App\Models\RepairRequest::PRIORITIES as $priority)
                <option value="{{ $priority }}" @selected(($filters['priority'] ?? '') === $priority)>{{ ucfirst($priority) }}</option>
            @endforeach
        </select>
    </div>
    <div class="filter-bar__group"><label class="filter-bar__label" for="dateFilter">Date</label>
        <input class="input" type="date" id="dateFilter" name="date" value="{{ $filters['date'] ?? '' }}">
    </div>
    <div class="filter-bar__group"><label class="filter-bar__label" for="sortFilter">Sort</label>
        <select id="sortFilter" name="sort">
            @foreach (['sla' => 'Priority first', 'newest' => 'Newest first', 'oldest' => 'Oldest first', 'amount-high' => 'Amount (high → low)'] as $key => $label)
                <option value="{{ $key }}" @selected(($filters['sort'] ?? 'sla') === $key)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="workspace-action-row"><button class="btn btn--primary btn--sm" type="submit" data-loading-text="Filtering…">Apply filters</button>
    <a class="btn btn--ghost btn--sm" id="clearFilters" href="{{ route('admin.estimates', $listView) }}">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>Clear
    </a></div>
</form>
<div class="filter-chips" id="filterChips">
    @foreach (array_filter($filters) as $field => $value)
        @php($chip = in_array($field, ['status', 'sort', 'priority'], true) ? Str::headline($value) : $value)
        <span class="filter-chip">{{ $chip }} <a href="{{ route('admin.estimates', $listView + \Illuminate\Support\Arr::except($filters, [$field])) }}" aria-label="Remove {{ $field }} filter">×</a></span>
    @endforeach
</div>
    <div class="table-wrap"><div class="table-scroll">
        <table class="table workspace-table workspace-table--cards" id="requestsTable" aria-label="Estimate requests">
            <thead><tr><th scope="col">Estimate ID</th><th scope="col">Property</th><th scope="col">Customer</th><th scope="col">Trade</th><th scope="col">Status</th><th scope="col">Priority</th><th scope="col" class="num">Estimate amount</th><th scope="col" class="num">NTE</th><th scope="col">Submitted</th><th scope="col" class="actions">Actions</th></tr></thead>
            <tbody id="requestsBody">
            @forelse ($requests as $repair)
                <tr data-estimate-row>
                    <td class="workspace-cell-wide"><div class="est-id-cell">
                        <span class="est-id-cell__icon est-id-cell__icon--blue" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        </span>
                        <div class="est-id-cell__text">
                            <div class="est-id-cell__id"><a data-estimate-link title="{{ $repair->number() }}" href="{{ route('admin.estimate-review', $repair) }}">{{ $repair->number() }}</a></div>
                        </div>
                    </div></td>
                    <td data-label="Property" class="workspace-cell-wide"><div class="property-cell">
                        <div class="property-cell__addr">{{ $repair->property_name ?: $repair->street_address }}</div>
                        <div class="property-cell__meta"><span>{{ $repair->city }}, {{ $repair->state }}</span><span class="dot"></span><span class="text-mono">{{ $repair->zip }}</span></div>
                    </div></td>
                    <td data-label="Customer">{{ $repair->customer->company_name ?: $repair->customer->name }}</td>
                    <td data-label="Trade">{{ implode(', ', array_unique(array_column($repair->descriptions, 'trade'))) }}</td>
                    <td data-label="Status"><span class="chip {{ $repair->statusClass(true) }}"><span class="chip__dot"></span>{{ $statuses[$repair->status] ?? Str::headline($repair->status) }}</span></td>
                    <td data-label="Priority">{{ ucfirst($repair->priority) }}</td>
                    <td class="num" data-label="Estimate amount">@if ($repair->draft)${{ $repair->draft->total }}@else — @endif
                        @if ($repair->draft?->over_nte)<span class="badge badge--danger">Over NTE</span>@endif
                        @if ($repair->draft?->lines->contains(fn ($line) => $line->flags !== []))<span class="badge badge--blue">Review flags</span>@endif</td>
                    <td class="num" data-label="NTE">{{ $repair->nte === null ? '—' : '$'.$repair->nte }}</td>
                    <td data-label="Submitted">{{ $repair->created_at->format('M j, Y H:i') }}</td>
                    <td class="actions workspace-cell-wide"><a class="btn btn--secondary btn--sm" href="{{ route('admin.estimate-review', $repair) }}">{{ $allEstimates ? 'View estimate' : 'Review' }}</a></td>
                </tr>
            @empty
                <tr><td colspan="10" class="workspace-empty">No estimate requests match these filters. <a href="{{ route('admin.estimates', $listView) }}">Clear filters</a></td></tr>
            @endforelse
            </tbody>
        </table>
    </div></div>
    @if ($requests->hasPages() || $requests->total())
    <div class="pagination" id="pagination">
        <span class="pagination__info" id="paginationInfo">Showing {{ $requests->firstItem() ?? 0 }}–{{ $requests->lastItem() ?? 0 }} of {{ $requests->total() }} estimates</span>
        <nav class="pagination__controls" aria-label="Pagination">
            @if ($requests->previousPageUrl())
                <a href="{{ $requests->previousPageUrl() }}" class="pagination__btn" aria-label="Previous page">‹</a>
            @else
                <button class="pagination__btn" type="button" aria-label="Previous page" disabled>‹</button>
            @endif
            @foreach ($requests->getUrlRange(max(1,$requests->currentPage()-2), min($requests->lastPage(),$requests->currentPage()+2)) as $page => $url)
                <a href="{{ $url }}" class="pagination__btn @if ($page === $requests->currentPage()) is-active @endif" @if ($page === $requests->currentPage()) aria-current="page" @endif>{{ $page }}</a>
            @endforeach
            @if ($requests->nextPageUrl())
                <a href="{{ $requests->nextPageUrl() }}" class="pagination__btn" aria-label="Next page">›</a>
            @else
                <button class="pagination__btn" type="button" aria-label="Next page" disabled>›</button>
            @endif
        </nav>
    </div>
@endif
</main>
@endsection
@push('scripts')
    <script src="{{ asset('front_assets/pages_js/estimate-list-navigation.js') }}" defer></script>
@endpush

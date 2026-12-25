@php
    $index = $staff ? 'admin.projects' : 'projects';
    $title = $staff ? 'Projects' : 'Approved Projects';
    $labels = ['' => 'All projects', 'scheduled' => 'Scheduled', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
    $colors = ['scheduled' => 'status--awaiting-customer', 'in_progress' => 'status--in-review', 'completed' => 'status--approved', 'cancelled' => 'status--declined'];
@endphp
<main class="app-content workspace-page">
    <header class="page-header">
        <div class="page-header__text">
            <h1 class="page-header__title">{{ $title }}</h1>
            <p class="page-header__subtitle">{{ $staff ? 'Track assignments, work progress, and completion.' : 'Track your approved repairs, progress, and invoices.' }}</p>
        </div>
    </header>
    <nav class="status-strip workspace-status" aria-label="Project status">
        @foreach ($labels as $status => $label)
            <a class="status-tile {{ ($filters['status'] ?? '') === $status ? 'is-active' : '' }}"
                href="{{ route($index, array_replace($filters, ['status' => $status ?: null])) }}"
                @if (($filters['status'] ?? '') === $status) aria-current="true" @endif>
                <span class="status-tile__body">
                    <span class="status-tile__label">{{ $label }}</span>
                    <strong class="status-tile__value">{{ $status === '' ? $counts->sum() : $counts->get($status, 0) }}</strong>
                </span>
            </a>
        @endforeach
    </nav>
    <form class="filter-bar workspace-filters" method="GET" action="{{ route($index) }}">
        <label class="label filter-bar__search">Search projects
            <input class="input" name="search" type="search" maxlength="100" placeholder="{{ $staff ? 'Address, reference, or customer' : 'Address or reference' }}" value="{{ $filters['search'] ?? '' }}">
        </label>
        <label class="label">Status
            <select class="select" name="status">
                @foreach ($labels as $value => $label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach
            </select>
        </label>
        <label class="label">Sort
            <select class="select" name="sort">
                @foreach (['newest' => 'Newest first', 'oldest' => 'Oldest first', 'address' => 'Address'] as $value => $label)<option value="{{ $value }}" @selected(($filters['sort'] ?? 'newest') === $value)>{{ $label }}</option>@endforeach
            </select>
        </label>
        <div class="workspace-action-row">
            <button class="btn btn--primary btn--sm" type="submit" data-loading-text="Filtering…">Apply filters</button>
            <a class="btn btn--ghost btn--sm" href="{{ route($index) }}">Clear filters</a>
        </div>
    </form>
    <div class="table-wrap">
        <div class="table-scroll">
            <table class="table workspace-table workspace-table--cards" aria-label="{{ $title }}">
                <thead><tr><th scope="col">Property</th>@if($staff)<th scope="col">Assigned estimator</th>@endif<th scope="col">Status</th><th scope="col">Start</th><th scope="col">Target completion</th><th scope="col">Action</th></tr></thead>
                <tbody>
                    @forelse ($projects as $item)
                        @php($url = route($staff ? 'admin.projects.show' : 'project-detail', $item))
                        <tr>
                            <td class="workspace-cell-wide">
                                <a class="workspace-table__title" href="{{ $url }}">{{ $item->address }}</a>
                                @if ($staff)<span class="workspace-table__secondary">{{ $item->customer->company_name ?: $item->customer->name }}</span>@endif
                            </td>
                            @if ($staff)<td data-label="Estimator">{{ $item->estimator?->name ?? 'Unassigned' }}</td>@endif
                            <td data-label="Status"><span class="chip {{ $colors[$item->status] ?? '' }}"><span class="chip__dot"></span>{{ $labels[$item->status] ?? Str::headline($item->status) }}</span></td>
                            <td data-label="Start">{{ $item->start_date?->format('M j, Y') ?? 'Not scheduled' }}</td>
                            <td data-label="Target completion">{{ $item->estimated_completion_date?->format('M j, Y') ?? 'Not scheduled' }}</td>
                            <td class="actions workspace-cell-wide"><a class="btn btn--secondary btn--sm" href="{{ $url }}">View project</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $staff ? 6 : 5 }}" class="workspace-empty">
                            @if (array_filter($filters))
                                No projects match these filters. <a href="{{ route($index) }}">Clear filters</a>
                            @else
                                {{ $staff ? 'Accepted estimates will appear here as Projects.' : 'Your Projects will appear here after you approve an estimate.' }}
                            @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="workspace-links">
        @include('admin.library.pagination', ['pages' => $projects])
    </div>
</main>

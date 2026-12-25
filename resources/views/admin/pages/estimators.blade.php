@extends('admin.layout.app')
@section('title', 'Estimators · BidFreq')
@section('workspace', 'enabled')
@section('content')
<main class="app-content workspace-page estimator-directory">
    <nav class="breadcrumbs" aria-label="Breadcrumb"><a href="{{ route('admin.dashboard') }}">Console</a><span class="breadcrumbs__sep">/</span><span aria-current="page">Estimators</span></nav>
    <header class="page-header">
        <div class="page-header__text">
            <h1 class="page-header__title">Estimators</h1>
            <p class="page-header__subtitle">Manage estimator contacts and see their Project assignments.</p>
        </div>
        <div class="page-header__actions"><a class="btn btn--primary" href="#estimator-create-form">Add estimator</a></div>
    </header>

    <form class="filter-bar workspace-filters" method="GET" action="{{ route('admin.estimators') }}">
        <label class="label filter-bar__search">Search estimators
            <input class="input" name="search" type="search" maxlength="100" placeholder="Name, email, or phone" value="{{ $filters['search'] ?? '' }}">
        </label>
        <label class="label">Availability
            <select class="select" name="status">
                <option value="">Any availability</option>
                @foreach (['active', 'inactive'] as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ Str::headline($status) }}</option>@endforeach
            </select>
        </label>
        <label class="label">Sort
            <select class="select" name="sort">
                <option value="name" @selected(($filters['sort'] ?? 'name') === 'name')>Name</option>
                <option value="newest" @selected(($filters['sort'] ?? '') === 'newest')>Newest first</option>
            </select>
        </label>
        <div class="workspace-action-row">
            <button class="btn btn--primary btn--sm" type="submit" data-loading-text="Filtering…">Apply filters</button>
            <a class="btn btn--ghost btn--sm" href="{{ route('admin.estimators') }}">Clear filters</a>
        </div>
    </form>

    <section class="sec estimator-results" aria-labelledby="estimator-results-title">
        <div class="sec__head">
            <h2 id="estimator-results-title" class="sec__title">Estimator directory</h2>
            <span class="chip status--draft">{{ $estimators->total() }} {{ Str::plural('estimator', $estimators->total()) }}</span>
        </div>
        <div class="sec__body table-scroll">
            <table class="table workspace-table workspace-table--cards" aria-label="Estimator directory">
                <thead><tr><th scope="col">Estimator</th><th scope="col">Contact</th><th scope="col">Projects</th><th scope="col">Availability</th><th scope="col">Action</th></tr></thead>
                <tbody>
                    @forelse ($estimators as $person)
                        <tr>
                            <td class="workspace-cell-wide"><a class="workspace-table__title" href="{{ route('admin.estimators.show', $person) }}">{{ $person->name }}</a></td>
                            <td class="workspace-cell-wide" data-label="Contact"><a href="mailto:{{ $person->email }}">{{ $person->email }}</a><span class="workspace-table__secondary">{{ $person->phone }}</span></td>
                            <td data-label="Projects">{{ $person->projects_count }}</td>
                            <td data-label="Availability"><span class="chip {{ $person->active ? 'chip--success' : 'status--draft' }}">{{ $person->active ? 'Active' : 'Inactive' }}</span></td>
                            <td class="actions workspace-cell-wide"><a class="btn btn--secondary btn--sm" href="{{ route('admin.estimators.show', $person) }}">View details</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="workspace-empty">
                            @if (array_filter($filters)) No estimators match these filters. <a href="{{ route('admin.estimators') }}">Clear filters</a>
                            @else No estimators have been added. @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
            @include('admin.library.pagination', ['pages' => $estimators])
        </div>
    </section>

    <details class="sec estimator-add" @if ($errors->hasAny(['name', 'email', 'phone', 'active'])) open @endif>
        <summary class="sec__head"><span class="sec__title">Add estimator</span><span class="workspace-note">Contact and availability</span></summary>
        <div class="sec__body" id="estimator-create-form">
            @include('admin.pages.estimator_form', ['estimator' => null])
        </div>
    </details>
</main>
@endsection

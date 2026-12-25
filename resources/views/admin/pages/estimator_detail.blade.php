@extends('admin.layout.app')
@section('title', 'Estimator details · BidFreq')
@section('workspace', 'enabled')
@section('content')
<main class="app-content workspace-page estimator-directory">
    <nav class="breadcrumbs" aria-label="Breadcrumb"><a href="{{ route('admin.estimators') }}">Estimators</a><span class="breadcrumbs__sep">/</span><span aria-current="page">Estimator details</span></nav>
    <header class="page-header">
        <div class="page-header__text">
            <h1 class="page-header__title">{{ $estimator->name }}</h1>
            <p class="page-header__subtitle"><span class="chip {{ $estimator->active ? 'chip--success' : 'status--draft' }}">{{ $estimator->active ? 'Active' : 'Inactive' }}</span> · {{ $projects->total() }} assigned {{ Str::plural('Project', $projects->total()) }}</p>
        </div>
        <div class="page-header__actions"><a class="btn btn--secondary" href="{{ route('admin.estimators') }}">Back to estimators</a></div>
    </header>
    <div class="estimator-detail-grid">
        <section class="sec" aria-labelledby="estimator-assignments-title">
            <div class="sec__head"><h2 id="estimator-assignments-title" class="sec__title">Assigned Projects</h2></div>
            <div class="sec__body table-scroll">
                <table class="table workspace-table workspace-table--cards" aria-label="Assigned Projects">
                    <thead><tr><th scope="col">Property</th><th scope="col">Status</th><th scope="col">Target completion</th></tr></thead>
                    <tbody>
                        @forelse ($projects as $item)
                            <tr>
                                <td class="workspace-cell-wide"><a class="workspace-table__title" href="{{ route('admin.projects.show', $item) }}">{{ $item->address }}</a></td>
                                <td data-label="Status"><span class="chip {{ match ($item->status) { 'completed' => 'status--approved', 'in_progress' => 'status--in-review', 'cancelled' => 'status--declined', default => 'status--awaiting-customer' } }}">{{ Str::headline($item->status) }}</span></td>
                                <td data-label="Target completion">{{ $item->estimated_completion_date?->format('M j, Y') ?? 'Not scheduled' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="workspace-empty">This estimator has no Project assignments yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @include('admin.library.pagination', ['pages' => $projects])
            </div>
        </section>
        <section class="sec" aria-labelledby="estimator-contact-title">
            <div class="sec__head"><h2 id="estimator-contact-title" class="sec__title">Contact and availability</h2></div>
            <div class="sec__body">@include('admin.pages.estimator_form')</div>
        </section>
    </div>
</main>
@endsection

@extends('front.layout.app')
@section('title', 'Dashboard · BidFreq')
@section('workspace', 'enabled')
@push('styles')
    <link rel="stylesheet" href="{{ asset('front_assets/pages_css/dashboard.css') }}">
@endpush
@section('content')
<main class="app-content workspace-page customer-dashboard">
    <section class="dash-hero">
        <div class="dash-hero__text">
            <h1 class="dash-hero__title">Welcome, {{ auth()->user()->first_name ?: auth()->user()->name }}</h1>
            <p class="dash-hero__sub">{{ $awaitingApprovalCount }} {{ Str::plural('estimate', $awaitingApprovalCount) }} awaiting your decision and {{ $openEstimateCount }} open {{ Str::plural('request', $openEstimateCount) }}.</p>
        </div>
        <div class="dash-hero__actions">
            <a class="btn btn--secondary" href="{{ route('estimate-request') }}">View requests</a>
            <a class="btn btn--primary" href="{{ route('new-estimate-request') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                New Estimate Request
            </a>
        </div>
    </section>

    @php($activeCount = $projectCounts->only(['scheduled', 'in_progress'])->sum())
    <section class="grid grid--4 mb-6 workspace-metrics" aria-label="Account summary">
        <div class="stat-card">
            <div class="stat-card__top"><span class="stat-card__label">Open requests</span><div class="stat-card__icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6"/></svg></div></div>
            <div class="stat-card__value">{{ $openEstimateCount }}</div>
            <a class="stat-card__delta" href="{{ route('estimate-request') }}">View all requests</a>
        </div>
        <div class="stat-card">
            <div class="stat-card__top"><span class="stat-card__label">Awaiting approval</span><div class="stat-card__icon stat-card__icon--violet"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg></div></div>
            <div class="stat-card__value">{{ $awaitingApprovalCount }}</div>
            <a class="stat-card__delta" href="{{ route('estimate-request', ['status' => 'approved']) }}">Review released estimates</a>
        </div>
        <div class="stat-card">
            <div class="stat-card__top"><span class="stat-card__label">Active Projects</span><div class="stat-card__icon stat-card__icon--emerald"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 21h18M5 21V7l8-4v18M19 21V11l-6-4"/></svg></div></div>
            <div class="stat-card__value">{{ $activeCount }}</div>
            <a class="stat-card__delta" href="#active-projects">Scheduled or ongoing</a>
        </div>
        <div class="stat-card">
            <div class="stat-card__top"><span class="stat-card__label">Outstanding on issued invoices</span><div class="stat-card__icon stat-card__icon--warning"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h5"/></svg></div></div>
            <div class="stat-card__value">{{ \App\Services\Estimates\EstimateDisplay::currency($billing['outstanding']) }}</div>
            <a class="stat-card__delta" href="#dashboard-invoices-heading">{{ $billing['count'] }} {{ Str::plural('invoice', $billing['count']) }} with a balance</a>
        </div>
    </section>

    <nav class="workspace-links" aria-label="Estimate and Project status">
        <a class="btn btn--secondary btn--sm" href="{{ route('estimate-request', ['status' => 'under_review']) }}">Under review · {{ $estimateCounts->only(['ai_pending', 'ai_retrying', 'ai_failed', 'draft', 'under_review'])->sum() }}</a>
        <a class="btn btn--secondary btn--sm" href="{{ route('estimate-request', ['status' => 'revision_requested']) }}">Revisions · {{ $revisionCount }}</a>
        <a class="btn btn--secondary btn--sm" href="{{ route('projects', ['status' => 'completed']) }}">Completed Projects · {{ $projectCounts->get('completed', 0) }}</a>
    </nav>

    <div class="dash-grid">
        <div class="dash-col">
            <section class="card" aria-labelledby="action-heading">
                <div class="card__header"><h2 class="card__title" id="action-heading">Awaiting your action</h2><span class="badge badge--violet">{{ $customerActionCount }}</span></div>
                <div class="card__body workspace-list">
                    @forelse ($customerActions as $estimate)
                        <div class="workspace-list__row">
                            <div><strong>{{ $estimate->customerStatus() }}</strong><p class="text-muted">{{ $estimate->street_address }} · {{ $estimate->updated_at->diffForHumans() }}</p></div>
                            <a class="btn btn--secondary btn--sm" href="{{ route('repair-requests.show', $estimate) }}">{{ $estimate->status === 'needs_info' ? 'Respond' : 'Review estimate' }}</a>
                        </div>
                    @empty
                        <p class="workspace-empty text-muted">No estimates need your action right now.</p>
                    @endforelse
                </div>
            </section>

            <section class="card" aria-labelledby="recent-heading">
                <div class="card__header"><h2 class="card__title" id="recent-heading">Recent estimates</h2><a class="btn btn--ghost btn--sm" href="{{ route('estimate-request') }}">All requests</a></div>
                <div class="card__body workspace-list">
                    @forelse ($recentEstimates as $estimate)
                        <div class="workspace-list__row">
                            <div><a class="workspace-list__title" href="{{ route('repair-requests.show', $estimate) }}">{{ $estimate->number() }}</a><p class="text-muted">{{ $estimate->street_address }}</p></div>
                            <div class="workspace-list__end">
                                <span class="chip {{ $estimate->statusClass() }}">{{ $estimate->customerStatus() }}</span>
                                @if ($estimate->currentRelease)<strong>{{ \App\Services\Estimates\EstimateDisplay::currency($estimate->currentRelease->snapshot['total']) }}</strong>@endif
                            </div>
                        </div>
                    @empty
                        <p class="workspace-empty text-muted">Your estimates will appear here after you submit a request.</p>
                    @endforelse
                </div>
            </section>
            @include('shared.workspace_activity', ['staff' => false])
        </div>
        <div class="dash-col">
            @include('shared.workspace_invoices', ['staff' => false])
            <section class="card" id="active-projects" aria-labelledby="active-projects-heading">
                <div class="card__header"><h2 class="card__title" id="active-projects-heading">Active Projects</h2><a class="btn btn--ghost btn--sm" href="{{ route('projects') }}">All projects</a></div>
                <div class="card__body workspace-list">
                    @forelse ($activeProjects as $project)
                        <div class="workspace-list__row">
                            <div><a class="workspace-list__title" href="{{ route('project-detail', $project) }}">{{ $project->address }}</a>
                                @if ($project->estimated_completion_date)<p class="text-muted">Target completion {{ $project->estimated_completion_date->format('M j') }}</p>@endif
                            </div>
                            <span class="chip {{ $project->status === 'scheduled' ? 'status--awaiting-customer' : 'status--in-review' }}">{{ Str::headline($project->status) }}</span>
                        </div>
                    @empty
                        <p class="workspace-empty text-muted">You have no scheduled or ongoing Projects.</p>
                    @endforelse
                </div>
            </section>
        </div>
    </div>
</main>
@endsection

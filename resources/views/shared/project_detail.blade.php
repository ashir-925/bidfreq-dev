@if ($project)
@php
    $fileRoute = $staff ? 'admin.projects.file' : 'projects.file';
    $open = ! in_array($project->status, ['completed', 'cancelled'], true);
    $statusClass = match ($project->status) {
        'completed' => 'status--approved',
        'in_progress' => 'status--in-review',
        'cancelled' => 'status--declined',
        default => 'status--awaiting-customer',
    };
    $sections = [
        'project-overview' => 'Overview', 'project-progress' => 'Progress',
        'project-orders' => 'Change Orders', 'project-billing' => 'Invoices & payments',
        'project-documents' => 'Documents',
    ];
    if ($staff && $open) {
        $sections['project-assignment'] = 'Assignment & dates';
    }
    $sections[$staff ? 'project-history' : 'project-activity'] = 'Activity';
@endphp
<div class="project-workspace" data-project-workspace>
    <header class="proj-header project-hero">
        <div class="proj-header__top">
            <div class="proj-header__property project-hero__status">
                <span class="chip {{ $statusClass }}"><span class="chip__dot"></span>{{ Str::headline($project->status) }}</span>
                <span class="project-hero__reference">{{ $project->repairRequest->number() }}</span>
            </div>
            <h1 class="proj-header__id">{{ $project->address }}</h1>
        </div>
        <dl class="proj-header__meta project-hero__facts">
            <div class="proj-header__meta-item">
                <dt class="proj-header__meta-label">Start date</dt>
                <dd class="proj-header__meta-value">{{ $project->start_date?->format('M j, Y') ?? 'Not scheduled' }}</dd>
            </div>
            <div class="proj-header__meta-item">
                <dt class="proj-header__meta-label">Target completion</dt>
                <dd class="proj-header__meta-value">{{ $project->estimated_completion_date?->format('M j, Y') ?? 'Not scheduled' }}</dd>
            </div>
            @if ($staff || $project->estimator_id)
                <div class="proj-header__meta-item">
                    <dt class="proj-header__meta-label">{{ $staff ? 'Assigned estimator' : 'Project team' }}</dt>
                    <dd class="proj-header__meta-value">{{ $staff ? ($project->estimator?->name ?? 'Unassigned') : 'Assigned' }}</dd>
                </div>
            @endif
            <div class="proj-header__meta-item">
                <dt class="proj-header__meta-label">Approved Project value</dt>
                <dd class="proj-header__meta-value">{{ \App\Services\Estimates\EstimateDisplay::currency($financial['figures']['Approved Project Value']) }}</dd>
            </div>
        </dl>
    </header>

    <nav class="project-tabs" data-project-tabs aria-label="Project sections">
        @foreach ($sections as $id => $label)
            <a id="{{ $id }}-tab" href="#{{ $id }}" data-project-tab>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($errors->any())
        <div class="alert alert--danger" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    <section class="project-panel" id="project-overview" data-project-panel>
        <div class="project-overview-grid">
            <section class="sec" aria-labelledby="project-approved-title">
                <div class="sec__head">
                    <div>
                        <h2 class="sec__title" id="project-approved-title">Approved estimate</h2>
                        <p class="sec__sub">Version {{ $project->release->version }} · {{ \App\Services\Estimates\EstimateDisplay::currency($project->release->snapshot['total']) }}</p>
                    </div>
                    <a class="btn btn--secondary btn--sm" href="{{ $staff ? route('admin.estimate-review', $project->repairRequest) : route('repair-requests.pdf', [$project->repairRequest, $project->release]) }}">{{ $staff ? 'Review estimate' : 'Download estimate PDF' }}</a>
                </div>
                <div class="sec__body table-scroll">
                    <table class="line-items workspace-table workspace-table--cards" aria-label="Approved estimate scope">
                        <thead><tr><th scope="col">Work item</th><th scope="col">Quantity / unit</th><th scope="col" class="num">Rate</th><th scope="col" class="num">Total</th></tr></thead>
                        <tbody>
                            @foreach ($project->release->snapshot['lines'] as $line)
                                <tr>
                                    <td class="workspace-cell-wide"><strong>{{ $line['name'] }}</strong>@if(filled($line['scope'] ?? null))<p class="workspace-note">{{ $line['scope'] }}</p>@endif</td>
                                    <td data-label="Quantity">{{ \App\Services\Estimates\EstimateDisplay::quantity($line['quantity']) }} {{ $line['unit'] }}</td>
                                    <td class="num" data-label="Rate">{{ \App\Services\Estimates\EstimateDisplay::currency($line['rate']) }}</td>
                                    <td class="num" data-label="Total">{{ \App\Services\Estimates\EstimateDisplay::currency($line['line_total']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
            <aside class="project-overview-side">
                <section class="sec" aria-labelledby="project-balance-title">
                    <div class="sec__head"><h2 class="sec__title" id="project-balance-title">Outstanding on issued invoices</h2></div>
                    <div class="sec__body project-overview-balance">
                        <strong class="project-metric">{{ \App\Services\Estimates\EstimateDisplay::currency($financial['figures']['Outstanding on Issued Invoices']) }}</strong>
                        <a class="btn btn--secondary btn--sm" href="#project-billing" data-project-jump>View invoices</a>
                    </div>
                </section>
                @if ($staff)
                    <section class="sec" aria-labelledby="project-contact-title">
                        <div class="sec__head"><h2 class="sec__title" id="project-contact-title">Customer details</h2></div>
                        <div class="sec__body project-contact">
                            <a class="workspace-list__title" href="{{ route('admin.customers.show', $project->customer) }}">{{ $project->customer->name }}</a>
                            @if ($project->customer->company_name)<p>{{ $project->customer->company_name }}</p>@endif
                            <a href="mailto:{{ $project->customer->email }}">{{ $project->customer->email }}</a>
                            @if ($project->customer->phone)<p>{{ $project->customer->phone }}</p>@endif
                        </div>
                    </section>
                @endif
                @if ($project->walkthrough_date || $project->certificate_reference)
                    <section class="sec" aria-labelledby="project-completion-title">
                        <div class="sec__head"><h2 class="sec__title" id="project-completion-title">Walkthrough and certificate</h2></div>
                        <div class="sec__body">
                            <dl class="billing-figures">
                                @if ($project->walkthrough_date)<div class="status-row"><dt>Walkthrough</dt><dd>{{ $project->walkthrough_date->format('M j, Y') }} · {{ Str::headline($project->walkthrough_status) }}</dd></div>@endif
                                @if ($project->certificate_reference)<div class="status-row"><dt>Certificate</dt><dd>{{ $project->certificate_reference }} · {{ $project->certificate_date?->format('M j, Y') }}</dd></div>@endif
                            </dl>
                            @if ($documents->contains('kind', 'certificate'))<a class="btn btn--secondary btn--sm" href="#project-documents" data-project-jump>View documents</a>@endif
                        </div>
                    </section>
                @endif
            </aside>
        </div>
    </section>

<section class="sec project-panel" id="project-progress" data-project-panel><div class="sec__head"><div><h2 class="sec__title">Daily progress</h2><p class="sec__sub">Reports and photos from the Project team</p></div></div><div class="sec__body">
@if ($staff && $open)
<details @if ($errors->has('report_date') || $errors->has('progress') || $errors->has('captions.*')) open @endif><summary class="btn btn--secondary btn--sm">Add daily report</summary>
<form method="POST" enctype="multipart/form-data" data-project-upload action="{{ route('admin.projects.report', $project) }}" class="mt-4 workspace-fields">@csrf
<div class="form-row"><label class="label">Report date <input type="date" class="input" name="report_date" value="{{ old('report_date', today()->toDateString()) }}" required></label>
<label class="label">Reported by <input class="input" name="reported_by" maxlength="150" value="{{ old('reported_by') }}" required></label></div>
<label class="label">Work progress <textarea class="textarea" name="progress" required>{{ old('progress') }}</textarea></label>
<label class="label">Internal notes <textarea class="textarea" name="notes">{{ old('notes') }}</textarea></label>
<div data-photo-rows>
<div class="form-row"><label class="label">Work photo <input class="input" type="file" name="photos[0]" accept="image/jpeg,image/png,image/webp"></label><label class="label">Photo caption <input class="input" name="captions[0]" maxlength="255"></label></div>
</div>
<button type="button" class="btn btn--ghost btn--sm" data-add-photo>Add another photo</button>
<button class="btn btn--primary" data-loading-text="Saving report…">Save daily report</button><p role="status" aria-live="polite" data-upload-feedback></p>
</form></details>
@endif
@forelse ($reports as $report)
<article class="project-report"><h3 class="sec__title"><time datetime="{{ $report->report_date->toDateString() }}">{{ $report->report_date->format('M j, Y') }}</time></h3>
@if ($staff)<p class="text-muted">Reported by {{ $report->reported_by }}</p>@endif
<p>{{ $report->progress }}</p>@if ($staff && $report->notes)<p>{{ $report->notes }}</p>@endif
@if ($report->files->isNotEmpty())<div class="photo-grid">
@foreach ($report->files as $file)
<div class="project-file-entry"><a class="photo-tile" href="{{ route($fileRoute, [$project, $file, 'preview' => 1]) }}" target="_blank" rel="noopener"><img class="photo-tile__img" loading="lazy" alt="{{ $file->caption ?: 'Project progress photo' }}" src="{{ route($fileRoute, [$project, $file, 'preview' => 1]) }}"><span class="photo-tile__label">{{ $file->caption ?: 'Open photo' }}</span></a>
<a class="btn btn--ghost btn--sm" href="{{ route($fileRoute, [$project, $file]) }}">Download photo</a>
@include('shared.project_file_remove')
</div>
@endforeach
</div>@endif
</article>
@empty<div class="project-empty"><strong>No daily reports yet</strong><p class="text-muted">Progress updates and site photos will appear here.</p></div>@endforelse
@include('admin.library.pagination', ['pages' => $reports])
</div></section>

<section class="sec project-panel" id="project-orders" data-project-panel><div class="sec__head"><h2 class="sec__title">Change Orders</h2></div><div class="sec__body">
@forelse ($orders as $order)
<article class="trade-group"><div class="trade-group__head"><strong>{{ $order->title }}</strong><span class="chip">{{ Str::headline($order->status) }}</span></div>
<div class="table-scroll"><table class="line-items"><thead><tr><th>Work item</th><th>Qty / unit</th><th class="num">Rate</th><th class="num">Total</th></tr></thead><tbody>
@foreach ($order->lines as $line)<tr><td>{{ $line['name'] }}
@if ($staff && $line['flags'])<p class="text-danger">{{ implode(' · ', $line['flags']) }}</p>@endif
@if ($staff && $line['override_reason'])<p class="text-muted">Original Library rate {{ \App\Services\Estimates\EstimateDisplay::currency($line['library_rate']) }} · {{ $line['override_reason'] }}</p>@endif
</td><td>{{ \App\Services\Estimates\EstimateDisplay::quantity($line['quantity']) }} {{ $line['unit'] }}</td><td class="num">{{ \App\Services\Estimates\EstimateDisplay::currency($line['rate']) }}</td><td class="num">{{ \App\Services\Estimates\EstimateDisplay::currency($line['line_total']) }}</td></tr>@endforeach
</tbody></table></div>
@if ($order->status === 'approved' && isset($financial['sources']['order:'.$order->id]))
    @php
        $billing = $financial['sources']['order:'.$order->id];
    @endphp
    <div class="sec__body">
        <div class="status-row"><span>Approved amount</span><strong>{{ \App\Services\Estimates\EstimateDisplay::currency($billing['approved']) }}</strong></div>
        <div class="status-row"><span>Invoiced</span><strong>{{ \App\Services\Estimates\EstimateDisplay::currency($billing['issued']) }}</strong></div>
        <div class="status-row"><span>Approved work not yet invoiced</span><strong>{{ \App\Services\Estimates\EstimateDisplay::currency($billing['uninvoiced']) }}</strong></div>
        @if ($staff && $billing['available'] !== $billing['uninvoiced'])
            <div class="status-row"><span>Available to allocate</span><strong>{{ \App\Services\Estimates\EstimateDisplay::currency($billing['available']) }}</strong></div>
        @endif
    </div>
@endif
@if ($open && $staff && in_array($order->status, ['draft', 'pending'], true))
<div class="sec__body">
@if ($order->status === 'draft')<details><summary class="btn btn--secondary btn--sm">Edit draft</summary>@include('admin.pages.project_order_form', ['order' => $order])</details>@endif
<form method="POST" action="{{ route('admin.projects.orders.status', [$project, $order]) }}" class="mt-4 workspace-action-row">@csrf @method('PATCH')
<button type="submit" name="status" value="{{ $order->status === 'draft' ? 'pending' : 'approved' }}" class="btn btn--primary btn--sm" @if($order->status === 'pending') data-confirm="Approve this Change Order and add it to the approved Project value?" @endif data-loading-text="Saving status…">{{ $order->status === 'draft' ? 'Submit for review' : 'Approve Change Order' }}</button>
<button type="submit" name="status" value="rejected" class="btn btn--danger-outline btn--sm" data-confirm="Reject this Change Order?" data-loading-text="Rejecting…">Reject</button>
</form></div>@endif
</article>
@empty<p class="text-muted">{{ $staff ? 'No Change Orders recorded.' : 'No approved Change Orders.' }}</p>@endforelse
@if ($staff && $open)<details><summary class="btn btn--secondary btn--sm">New Change Order</summary>@include('admin.pages.project_order_form', ['order' => null])</details>@endif
</div></section>

@include('shared.project_billing')
<section class="sec project-panel" id="project-documents" data-project-panel><div class="sec__head"><div><h2 class="sec__title">Documents</h2><p class="sec__sub">Supporting files and completion certificates</p></div></div><div class="sec__body">
@forelse ($documents as $file)
    <article class="project-document">
        <div class="project-document__name">
            <span class="sec__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M8 13h8M8 17h8"/></svg></span>
            <div><strong>{{ $file->name }}</strong><p class="workspace-note">{{ $file->caption ?: ($file->kind === 'certificate' ? 'Completion certificate' : 'Supporting document') }}</p></div>
        </div>
        <div class="workspace-action-row">
            <a class="btn btn--secondary btn--sm" href="{{ route($fileRoute, [$project, $file]) }}" aria-label="Download {{ $file->name }}">Download</a>
            @include('shared.project_file_remove')
        </div>
    </article>
@empty<div class="project-empty"><strong>No documents uploaded</strong><p class="text-muted">Supporting files and completion certificates will appear here.</p></div>@endforelse
@if ($staff && $open)
<form method="POST" enctype="multipart/form-data" data-project-upload action="{{ route('admin.projects.document', $project) }}" class="mt-4 workspace-fields project-doc-form">@csrf
<input type="hidden" name="submission_key" value="{{ old('submission_key', Str::uuid()) }}">
<label class="label">Supporting document (required) <input type="file" class="input" name="document" required></label>
<label class="label">Caption (optional) <input class="input" name="caption" maxlength="255" value="{{ old('caption') }}"></label>
<button class="btn btn--secondary" data-loading-text="Uploading…">Upload document</button><p role="status" aria-live="polite" data-upload-feedback></p>
</form>@endif
</div></section>


    @if ($staff && $open)
        <section class="project-panel project-management-grid" id="project-assignment" data-project-panel>
            @include('admin.pages.project_management')
        </section>
    @endif

    @if ($staff)
        <section class="sec project-panel" id="project-history" data-project-panel>
            <div class="sec__head"><h2 class="sec__title">Project history</h2></div>
            <div class="sec__body">
                <ol class="project-activity-list">
                    @forelse ($events as $event)
                        @php
                            $before = $event->details['before'] ?? null;
                            $after = $event->details['after'] ?? null;
                            $status = is_string($after) ? $after : ($after['status'] ?? null);
                            $previousStatus = is_string($before) ? $before : ($before['status'] ?? null);
                            $invoiceId = $event->details['invoice_id'] ?? null;
                        @endphp
                        <li class="project-activity-item">
                            <div>
                                <strong class="project-activity-title">{{ Str::headline($event->action) }}</strong>
                                @if ($invoiceId)<p class="workspace-note">Invoice #{{ $invoiceId }}</p>@endif
                                @if (is_string($status) && $status !== $previousStatus)<span class="chip status--draft">{{ Str::headline($status) }}</span>@endif
                            </div>
                            <time class="workspace-note" datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->format('M j, Y · g:i A') }}</time>
                        </li>
                    @empty
                        <li class="workspace-empty text-muted">No history has been recorded.</li>
                    @endforelse
                </ol>
                @include('admin.library.pagination', ['pages' => $events])
            </div>
        </section>
    @else
        <section class="sec project-panel" id="project-activity" data-project-panel>
            <div class="sec__head"><h2 class="sec__title">Project activity</h2></div>
            <div class="sec__body">
                <ol class="project-activity-list">
                    @forelse ($activity as $update)
                        <li class="project-activity-item">
                            <strong class="project-activity-title">{{ $update['title'] }}</strong>
                            <time class="workspace-note" datetime="{{ $update['date']->toIso8601String() }}">{{ $update['date']->format('M j, Y · g:i A') }}</time>
                        </li>
                    @empty
                        <li class="workspace-empty text-muted">Project updates will appear here as work progresses.</li>
                    @endforelse
                </ol>
                @include('admin.library.pagination', ['pages' => $activity])
            </div>
        </section>
    @endif
</div>
@else
    <section class="sec"><div class="sec__body">Select a Project to see its details. <a href="{{ route('projects') }}">Open Approved Projects</a></div></section>
@endif

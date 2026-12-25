@extends('front.layout.app')
@section('title', 'Estimate Details · BidFreq')
@section('workspace', 'enabled')
@push('styles')
    <link rel="stylesheet" href="{{ asset('front_assets/pages_css/estimate_request_detail.css') }}">
@endpush
@section('content')
<main class="app-content workspace-page workspace-estimate-detail">
    <nav class="breadcrumbs" aria-label="Breadcrumb"><a href="{{ route('estimate-request') }}">Estimate Requests</a><span class="breadcrumbs__sep">/</span><span>Estimate Details</span></nav>
    <header class="page-header">
        <div class="page-header__text"><h1 class="page-header__title">Estimate Details</h1>
            @if ($repair)<p class="page-header__subtitle">{{ $repair->status === 'approved' ? 'Human-verified estimate ready for your review.' : $repair->customerStatus() }}</p>@endif
        </div>
        @if ($release = $repair?->currentRelease)
            <div class="page-header__actions"><a class="btn btn--secondary" href="{{ route('repair-requests.pdf', [$repair, $release]) }}">Download PDF</a><button type="button" class="btn btn--ghost" data-estimate-print>Print</button></div>
        @endif
    </header>
    @if ($repair)
        <nav class="workspace-links" aria-label="Estimate sections">
            @if ($release)
                <a class="btn btn--secondary btn--sm" href="#estimate-scope">Scope and pricing</a>
                <a class="btn btn--secondary btn--sm" href="#estimate-decision">{{ $repair->status === 'approved' ? 'Review decision options' : 'Estimate total' }}</a>
                <a class="btn btn--ghost btn--sm" href="#estimate-versions">Version history</a>
            @endif
            <a class="btn btn--ghost btn--sm" href="#submitted-evidence">Submitted evidence</a>
        </nav>
        <div class="detail-grid">
            <div class="detail-main">
                <section class="est-header">
                    <div class="est-header__top">
                        <div class="est-header__eyebrow">{{ $release ? 'Estimate ID' : 'Estimate request' }}</div>
                        <div class="est-header__id">{{ $repair->number() }} <span class="chip {{ $repair->statusClass() }}"><span class="chip__dot"></span>{{ $repair->customerStatus() }}</span></div>
                        <div class="est-header__property">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg><span>{{ $repair->street_address }}, {{ $repair->city }}, {{ $repair->state }} {{ $repair->zip }}</span>
                            <span class="dot"></span><span>{{ collect($repair->descriptions)->pluck('trade')->unique()->implode(' / ') }}</span>
                            @php($photoCount = $repair->files->where('kind', 'photo')->count())
                            <span class="dot"></span><span>{{ $photoCount }} {{ Str::plural('photo', $photoCount) }}</span>
                        </div>
                    </div>
                    <div class="est-header__meta">
                        <div class="est-header__meta-item"><div class="est-header__meta-label">Submitted</div><div class="est-header__meta-value">{{ $repair->created_at->format('M j, Y · g:i A') }}</div></div>
                        @if ($release)
                            <div class="est-header__meta-item"><div class="est-header__meta-label">Released version</div><div class="est-header__meta-value">{{ $release->version }} · {{ $release->created_at->format('M j, Y') }}</div></div>
                        @endif
                    </div>
                </section>
                @if ($repair->status === 'needs_info' || $repair->status === 'declined')
                    <section class="sec"><div class="sec__head"><div class="sec__title">{{ $repair->customerStatus() }}</div></div><div class="sec__body">
                        <p>{{ $repair->events->firstWhere('action', $repair->status)?->details['message'] ?? '' }}</p>
                        @if ($repair->status === 'needs_info')
                            <form class="workspace-fields" method="POST" enctype="multipart/form-data" action="{{ route('repair-requests.respond', $repair) }}">
                                @csrf
                                <label class="label" for="customer-info">Additional information</label>
                                <textarea id="customer-info" class="textarea" name="message" maxlength="3000">{{ is_string(old('message')) ? old('message') : '' }}</textarea>
                                @include('shared.auth-field-error', ['name' => 'message'])
                                <label class="label" for="customer-files">Photos or supporting files</label>
                                <input id="customer-files" class="input" type="file" name="files[]" multiple>
                                @include('shared.auth-field-error', ['name' => 'files'])
                                <button class="btn btn--primary mt-2" type="submit" data-loading-text="Sending information…">Send information</button>
                            </form>
                        @endif
                    </div></section>
                @endif
                @if ($release)
                    <section class="sec" id="estimate-scope">
                        <div class="sec__head"><div class="sec__head-left"><div class="sec__icon sec__icon--emerald">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
                </div><div><div class="sec__title">Scope of Work</div><div class="sec__sub">Reviewed and approved by a BidFreq estimator</div></div></div><span class="tag-verified">Human Verified</span></div>
                        <div class="sec__body">
                            <div class="trade-group">
                                <div class="trade-group__head">
                                    <div class="trade-group__title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg> {{ collect($repair->descriptions)->pluck('trade')->unique()->implode(' / ') ?: 'Estimate line items' }}</div>
                                    <div class="trade-group__total">{{ \App\Services\Estimates\EstimateDisplay::currency($release->snapshot['total']) }}</div>
                                </div>
                                <div class="table-scroll"><table class="line-items workspace-table workspace-table--cards" aria-label="Approved scope and pricing">
                                    <thead><tr><th scope="col">Description</th><th scope="col">Qty / unit</th><th scope="col" class="num">Unit rate</th><th scope="col" class="num">Total</th></tr></thead>
                                    <tbody>@foreach ($release->snapshot['lines'] as $line)
                                        <tr><td class="desc workspace-cell-wide"><strong>{{ $line['name'] }}</strong>@if (!empty($line['scope']))<span>{{ $line['scope'] }}</span>@endif</td>
                                            <td data-label="Quantity" class="workspace-cell-wide"><span class="qty-cell"><strong>{{ \App\Services\Estimates\EstimateDisplay::quantity($line['quantity']) }}</strong><span>{{ $line['unit'] }}</span></span></td>
                                            <td class="num" data-label="Unit rate">{{ \App\Services\Estimates\EstimateDisplay::currency($line['rate']) }}</td>
                                            <td class="num" data-label="Total">{{ \App\Services\Estimates\EstimateDisplay::currency($line['line_total']) }}</td></tr>
                                    @endforeach</tbody>
                                </table></div>
                            </div>
                        </div>
                    </section>
                    @foreach (['assumptions' => 'Assumptions', 'exclusions' => 'Exclusions'] as $field => $title)
                        @if (! empty($release->snapshot['analysis'][$field]))
                            <section class="sec"><div class="sec__head"><div class="sec__title">{{ $title }}</div></div>
                                <div class="sec__body"><ul class="estimate-note-list">
                                    @foreach ($release->snapshot['analysis'][$field] as $note)
                                        <li class="list-item"><span class="list-item__marker list-item__marker--{{ $field === 'assumptions' ? 'assume' : 'exclude' }}" aria-hidden="true">{{ $field === 'assumptions' ? '✓' : '×' }}</span><span>{{ $note }}</span></li>
                                    @endforeach
                                </ul></div>
                            </section>
                        @endif
                    @endforeach
                @else
                    <section class="sec"><div class="sec__body">Your request is under review. We will email you as soon as your estimate is ready.</div></section>
                @endif
                <section class="sec" id="submitted-evidence">
                    <div class="sec__head"><div class="sec__head-left"><div class="sec__icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg></div>
                        <div><div class="sec__title">Submitted Evidence</div><div class="sec__sub">{{ $repair->files->count() }} {{ Str::plural('attachment', $repair->files->count()) }} from your request</div></div>
                    </div></div>
                    <div class="sec__body">
                        @if ($repair->files->isNotEmpty())
                            <div class="evidence-gallery">
                                @foreach ($repair->files->values() as $file)
                                    @php($isImage = in_array($file->mime, \App\Models\RepairRequest::PHOTO_MIMES, true))
                                    @php($download = route('repair-requests.download', [$repair, $file]))
                                    @php($label = ($isImage ? 'Photo ' : 'Document ').$loop->iteration)
                                    <article class="evidence-attachment">
                                        @if ($isImage)
                                            <a class="evidence-attachment__preview" href="{{ route('repair-requests.image', [$repair, $file]) }}"
                                                target="_blank" rel="noopener" data-estimate-evidence data-file-label="{{ $label }}"
                                                data-file-name="{{ $file->name }}" data-file-download="{{ $download }}" aria-label="Preview {{ $label }}">
                                                <img src="{{ route('repair-requests.image', [$repair, $file]) }}" alt="" loading="lazy">
                                                <span class="evidence-attachment__view" aria-hidden="true">Preview</span>
                                            </a>
                                        @endif
                                        <div class="evidence-attachment__meta">
                                            <div><strong>{{ $label }}</strong>
                                                @if ($file->trade)<span class="workspace-note">{{ $file->trade }}</span>@endif
                                                @unless ($isImage)<span class="workspace-note evidence-attachment__filename" title="{{ $file->name }}">{{ $file->name }}</span>@endunless
                                            </div>
                                            <a class="btn btn--ghost btn--sm" href="{{ $download }}" aria-label="Download {{ $label }}">Download</a>
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        @else
                            <p class="text-muted">No attachments were submitted with this request.</p>
                        @endif
                        <details class="estimate-submitted-details">
                            <summary>Request description and measurements</summary>
                            <p><strong>Home size:</strong> {{ \App\Services\Estimates\EstimateDisplay::quantity($repair->home_sqft) }} sq ft · {{ $repair->stories }} {{ Str::plural('story', $repair->stories) }}</p>
                            <p><strong>Priority:</strong> {{ ucfirst($repair->priority) }}</p>
                            @foreach ($repair->descriptions as $item)<p><strong>{{ $item['trade'] }}:</strong> {{ $item['description'] }}</p>@endforeach
                            @foreach ($repair->dimensions as $area)
                                <p><strong>{{ $area['label'] }}</strong>
                                @foreach (['length' => 'Length', 'width' => 'Width', 'height' => 'Height', 'area' => 'Area'] as $key => $label)
                                    @if (isset($area[$key])) · {{ $label }} {{ \App\Services\Estimates\EstimateDisplay::quantity((string) $area[$key]) }} {{ $key === 'area' ? 'sq ft' : 'ft' }} @endif
                                @endforeach
                                </p>
                            @endforeach
                        </details>
                    </div>
                </section>
            </div>
            <aside class="detail-side">
                @if ($release)
                    <section class="action-card" id="estimate-decision" aria-label="Estimate decision">
                        <div class="action-card__top">
                            <div class="action-card__label">Final Estimate</div>
                            <div class="action-card__amount">{{ '$'.\App\Services\Estimates\EstimateDisplay::money($release->snapshot['total']) }}</div>
                            <div class="action-card__sub">Human-verified · Version {{ $release->version }}</div>
                        </div>
                        <div class="action-card__body">
                            @if ($project = $repair->project)
                                <a class="btn btn--secondary btn--block" href="{{ route('project-detail', $project) }}">View project</a>
                            @endif
                            @if ($repair->status === 'approved' && ! $release->decided_at)
                                <p class="workspace-note">Approving this estimate creates a Project for the released scope.</p>
                                <button type="button" class="btn btn--success btn--lg btn--block" data-open-estimate-modal="approveModal" @if ($errors->any() && old('decision') === 'approve') data-open-on-load @endif>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg> Approve Estimate
                                </button>
                                <button type="button" class="btn btn--secondary btn--block" data-open-estimate-modal="revisionModal" @if ($errors->any() && old('decision') === 'revise') data-open-on-load @endif>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.3 2.5L3 8"/><path d="M3 3v5h5"/></svg> Request Revision
                                </button>
                                <button type="button" class="btn btn--danger-outline btn--block" data-open-estimate-modal="declineModal" @if ($errors->any() && old('decision') === 'reject') data-open-on-load @endif>
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg> Decline
                                </button>
                            @endif
                            <a class="btn btn--ghost btn--block" href="{{ route('repair-requests.pdf', [$repair, $release]) }}">Download PDF</a>
                        </div>
                    </section>

                    <section class="sec" id="estimate-versions">
                        <div class="sec__head"><div class="sec__head-left"><div class="sec__icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></div>
                            <div><div class="sec__title">Status history</div><div class="sec__sub">Submitted request and released estimates</div></div>
                        </div></div>
                        <div class="sec__body"><ol class="mini-timeline estimate-note-list">
                            <li class="mini-tl-item is-done"><span class="mini-tl-dot" aria-hidden="true"></span><div class="mini-tl-body">
                                <div class="mini-tl-title">Request submitted</div><div class="mini-tl-meta">{{ $repair->created_at->format('M j, Y · g:i A') }}</div>
                            </div></li>
                            @foreach ($repair->releases->reverse() as $version)
                                <li @class(['mini-tl-item', 'is-done' => $version->decided_at, 'is-active' => $version->is($release) && ! $version->decided_at])>
                                    <span class="mini-tl-dot" aria-hidden="true"></span><div class="mini-tl-body">
                                        <a class="mini-tl-title" href="{{ route('repair-requests.pdf', [$repair, $version]) }}">Version {{ $version->version }} PDF</a>
                                        <div class="mini-tl-meta">{{ $version->created_at->format('M j, Y') }}
                                            @unless ($version->is($release)) · Superseded @endunless
                                            @if ($version->decision) · {{ ['approve' => 'Approved', 'reject' => 'Declined', 'revise' => 'Revision requested'][$version->decision] }} @endif
                                        </div>
                                        @if ($version->customer_comment)<p>{{ $version->customer_comment }}</p>@endif
                                    </div>
                                </li>
                            @endforeach
                        </ol></div>
                    </section>
                @endif
            </aside>
        </div>
        @if ($repair->files->contains(fn ($file) => in_array($file->mime, \App\Models\RepairRequest::PHOTO_MIMES, true)))
            <dialog class="workspace-decision-dialog evidence-dialog" id="estimate-evidence-preview" aria-labelledby="estimate-evidence-title">
                <div class="modal__header">
                    <h2 class="modal__title" id="estimate-evidence-title">Photo preview</h2>
                    <form method="dialog"><button class="modal__close" type="submit" aria-label="Close photo preview">×</button></form>
                </div>
                <div class="modal__body">
                    <img data-evidence-image alt="">
                    <p data-evidence-unavailable hidden>The preview is unavailable. You can download the original photo.</p>
                </div>
                <div class="modal__footer">
                    <p class="text-muted" data-evidence-name></p>
                    <a class="btn btn--secondary btn--sm" data-evidence-download>Download photo</a>
                </div>
            </dialog>
        @endif
        @if ($release && $repair->status === 'approved' && ! $release->decided_at)
            @foreach (['approve' => ['approveModal','Approve estimate'], 'revise' => ['revisionModal','Request a revision'], 'reject' => ['declineModal','Decline estimate']] as $decision => [$id, $title])
                <dialog class="workspace-decision-dialog" id="{{ $id }}" aria-labelledby="{{ $id }}-title">
                    <form class="modal" method="POST" action="{{ route('repair-requests.decision', $repair) }}">
                        @csrf
                        <input type="hidden" name="release_id" value="{{ $release->id }}">
                        <input type="hidden" name="decision" value="{{ $decision }}">
                        <div class="modal__header"><h2 class="modal__title" id="{{ $id }}-title">{{ $title }}</h2><button type="button" class="modal__close" data-close-estimate-modal aria-label="Close dialog">×</button></div>
                        <div class="modal__body workspace-fields">
                            <p class="workspace-note">Version {{ $release->version }} · {{ \App\Services\Estimates\EstimateDisplay::currency($release->snapshot['total']) }}</p>
                            @if ($decision === 'approve')
                                <div>
                                    <label for="estimate-signature" class="label">Full name</label>
                                    <input class="input" id="estimate-signature" name="signature" autocomplete="name" required minlength="3" maxlength="150" value="{{ is_string(old('signature')) ? old('signature') : '' }}">
                                    @include('shared.auth-field-error', ['name' => 'signature'])
                                </div>
                                <label class="workspace-acceptance"><input type="checkbox" name="acceptance" value="1" required> I approve this scope and its total.</label>
                                @include('shared.auth-field-error', ['name' => 'acceptance'])
                            @else
                                <label class="label" for="{{ $id }}-comment">{{ $decision === 'revise' ? 'What needs to change?' : 'Reason (optional)' }}</label>
                                <textarea class="textarea" id="{{ $id }}-comment" name="comment" maxlength="2000" @required($decision === 'revise')>{{ old('decision') === $decision && is_string(old('comment')) ? old('comment') : '' }}</textarea>
                                @include('shared.auth-field-error', ['name' => 'comment'])
                            @endif
                        </div>
                        <div class="modal__footer">
                            <button type="button" class="btn btn--ghost" data-close-estimate-modal>Cancel</button>
                            <button type="submit" class="btn btn--primary" data-loading-text="Recording decision…">{{ $title }}</button>
                        </div>
                    </form>
                </dialog>
            @endforeach
        @endif
    @else
        <section class="sec"><div class="sec__body">Select a request to see its details. <a href="{{ route('estimate-request') }}">View Estimate Requests</a></div></section>
    @endif
</main>
@endsection
@push('scripts')
    <script src="{{ asset('front_assets/pages_js/estimate_request_detail.js') }}" defer></script>
@endpush

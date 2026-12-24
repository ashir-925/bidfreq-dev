<section class="sec" id="project-billing">
    <div class="sec__head"><h2 class="sec__title">Invoices and payments</h2></div>
    <div class="sec__body">
        <section class="trade-group billing-summary" aria-labelledby="billing-summary-title">
            <div class="trade-group__head"><h3 class="sec__title" id="billing-summary-title">Project financial summary</h3></div>
            <dl class="billing-figures">
                @foreach ($financial['figures'] as $label => $amount)
                    <div class="status-row">
                        <dt>{{ $label }}</dt>
                        <dd>{{ \App\Services\Estimates\EstimateDisplay::currency($amount) }}</dd>
                    </div>
                @endforeach
            </dl>
            <p class="billing-summary__note">Only outstanding amounts on issued invoices are payable now.</p>
        </section>

        @if ($staff && $project->status !== 'cancelled')
            @if (collect($financial['sources'])->contains(fn ($source) => \App\Services\ProjectFinance::money($source['available'])->isPositive()))
                <details class="billing-create" @if(old('billing_form') === 'invoice-create') open @endif>
                    <summary class="btn btn--secondary btn--sm">Create invoice</summary>
                    @include('admin.pages.partials.project_invoice_form', ['draft' => null, 'sources' => $financial['sources']])
                </details>
            @else
                <p class="text-muted">All approved work is already allocated to issued or draft invoices.</p>
            @endif
        @endif

        @forelse ($invoices as $invoice)
            @php
                $sent = $invoice->status === 'sent';
                $paid = $invoice->netPaid();
                $balance = $invoice->balance($paid);
                $attempt = $invoice->payments->first(fn ($payment) => $payment->provider !== 'manual' && in_array($payment->status, \App\Models\ProjectPayment::OPEN_STATUSES, true));
                $visiblePayments = $staff ? $invoice->payments : $invoice->payments->filter(fn ($payment) => $payment->provider !== 'manual' || $payment->status === 'refunded');
            @endphp
            <article class="trade-group billing-invoice" id="invoice-{{ $invoice->id }}">
                <div class="trade-group__head">
                    <strong>{{ Str::headline($invoice->invoice_type) }} invoice #{{ $invoice->id }}</strong>
                    <span class="chip">{{ $sent ? 'Issued' : Str::headline($invoice->status) }}</span>
                </div>
                <div class="sec__body">
                    @foreach ($invoice->lines as $line)
                        <div class="status-row"><span>{{ $line['description'] }}</span><strong>{{ \App\Services\Estimates\EstimateDisplay::currency($line['amount']) }}</strong></div>
                    @endforeach
                    <div class="status-row"><span>Invoice total</span><strong>{{ \App\Services\Estimates\EstimateDisplay::currency($invoice->total) }}</strong></div>
                    @if ($sent)
                        <div class="status-row"><span>Net paid</span><strong>{{ \App\Services\Estimates\EstimateDisplay::currency((string) $paid) }}</strong></div>
                        <div class="status-row"><span>Outstanding on this invoice</span><strong>{{ \App\Services\Estimates\EstimateDisplay::currency((string) $balance) }}</strong></div>
                    @endif
                    <p class="mt-4">Due {{ $invoice->due_date->format('M j, Y') }}
                        @if ($sent)
                            · {{ $invoice->paymentStatus($paid) }}
                            @if ($invoice->overdue($paid)) <span class="chip chip--danger">Overdue</span>@endif
                        @endif
                    </p>
                    @if ($invoice->issued_at)<p class="text-muted">Issued {{ $invoice->issued_at->format('M j, Y') }}</p>@endif

                    @if ($visiblePayments->isNotEmpty())
                        <details class="mt-4">
                            <summary class="btn btn--ghost btn--sm">Payment and refund history</summary>
                            @foreach ($visiblePayments as $payment)
                                <div class="status-row">
                                    <span>
                                        @if ($payment->status === 'refunded')
                                            Refund
                                        @elseif ($payment->provider === 'manual')
                                            External record · Unverified
                                        @else
                                            {{ $payment->method ?? 'Card' }} · {{ Str::headline($payment->status) }}
                                        @endif
                                        @if ($payment->received_on) · {{ $payment->received_on->format('M j, Y') }}@endif
                                        @if ($staff && $payment->external_reference) · {{ $payment->external_reference }}@endif
                                    </span>
                                    <strong>{{ $payment->status === 'refunded' ? '−' : '' }}{{ \App\Services\Estimates\EstimateDisplay::currency($payment->amount) }}</strong>
                                </div>
                                @if ($staff && $payment->status === 'refunded')
                                    @if ($payment->refund_reason)<p class="text-muted">{{ $payment->refund_reason }}</p>@endif
                                    @include('admin.pages.partials.project_refund_form', ['refund' => $payment])
                                @endif
                            @endforeach
                        </details>
                    @endif

                    @if ($attempt)
                        <p class="mt-4">Card attempt for {{ \App\Services\Estimates\EstimateDisplay::currency($attempt->amount) }} · {{ Str::headline($attempt->status) }}</p>
                        <div class="page-header__actions billing-actions">
                            <form method="POST" action="{{ route($staff ? 'admin.projects.payment.verify' : 'projects.payment.verify', [$project, $invoice]) }}">@csrf <button class="btn btn--secondary btn--sm" data-loading-text="Checking payment…">Check card payment</button></form>
                            <form method="POST" action="{{ route($staff ? 'admin.projects.payment.cancel' : 'projects.payment.cancel', [$project, $invoice]) }}">@csrf <button class="btn btn--ghost btn--sm" data-loading-text="Clearing attempt…">Clear card attempt</button></form>
                        </div>
                    @endif

                    @if (!$staff && $sent && $balance->isPositive() && $balance->isLessThan(\App\Services\ProjectCardPayments::MIN_AMOUNT))
                        <p class="text-muted">The remaining balance is below the $0.50 card minimum. Contact BidFreq for assistance.</p>
                    @elseif (!$staff && $sent && $balance->isGreaterThanOrEqualTo(\App\Services\ProjectCardPayments::MIN_AMOUNT))
                        @php($cardMax = \Brick\Math\BigDecimal::min($balance, \App\Services\ProjectCardPayments::MAX_AMOUNT))
                        @if (config('project_payments.stripe.key') && config('project_payments.stripe.secret'))
                            <form method="POST" data-stripe-payment data-key="{{ config('project_payments.stripe.key') }}" data-verify-url="{{ route('projects.payment.verify', [$project, $invoice]) }}"
                                action="{{ route('projects.payment.start', [$project, $invoice]) }}" class="mt-4 billing-form">
                                @csrf
                                <input type="hidden" name="reference" value="{{ $attempt?->reference ?? Str::uuid() }}">
                                <label class="label billing-date">Card payment amount (USD)
                                    <input class="input" name="amount" type="number" required min="{{ \App\Services\ProjectCardPayments::MIN_AMOUNT }}" max="{{ $cardMax }}" step="0.01"
                                        value="{{ $attempt?->amount ?? (string) $cardMax }}" @readonly($attempt)>
                                </label>
                                <button class="btn btn--primary btn--sm" type="button" data-prepare-payment>{{ $attempt ? 'Resume card payment' : 'Enter card details' }}</button>
                                <div data-payment-fields hidden class="mt-4">
                                    <div class="label" id="stripe-card-label-{{ $invoice->id }}">Card details</div>
                                    <div class="input" data-stripe-card aria-labelledby="stripe-card-label-{{ $invoice->id }}"></div>
                                    <button class="btn btn--primary mt-4" type="button" data-confirm-payment>Confirm card payment</button>
                                    <button class="btn btn--secondary mt-4" type="button" data-check-payment>Check payment status</button>
                                </div>
                                <p role="status" aria-live="polite" data-payment-feedback></p>
                            </form>
                        @else
                            <p class="text-muted">Card payment is currently unavailable.</p>
                        @endif
                    @endif

                    @if ($staff && $invoice->status !== 'cancelled')
                        @if ($invoice->status === 'draft' && $project->status !== 'cancelled')
                            <details class="mt-4" @if(old('billing_form') === 'invoice-'.$invoice->id) open @endif>
                                <summary class="btn btn--secondary btn--sm">Edit or issue draft</summary>
                                @include('admin.pages.partials.project_invoice_form', ['draft' => $invoice, 'sources' => $editAllocations[$invoice->id]])
                            </details>
                        @endif
                        <div class="billing-actions mt-4">
                            @if ($sent && !$attempt && $paid->isPositive())
                                @include('admin.pages.partials.project_refund_form', ['refund' => null])
                            @endif
                            @if (!$attempt && !$paid->isPositive())
                                <form method="POST" action="{{ route('admin.projects.invoice', [$project, $invoice]) }}">
                                    @csrf
                                    <input type="hidden" name="revision" value="{{ $invoice->revision }}">
                                    <button class="btn btn--danger-outline btn--sm" name="status" value="cancelled" data-loading-text="Cancelling invoice…">Cancel {{ $sent ? 'invoice' : 'draft' }}</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </div>
            </article>
        @empty
            <p class="text-muted">{{ $staff ? 'No invoices have been created.' : 'No invoices have been issued.' }}</p>
        @endforelse
        @include('admin.library.pagination', ['pages' => $invoices])
    </div>
</section>

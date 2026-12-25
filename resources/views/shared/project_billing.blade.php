<section class="project-panel billing-workspace" id="project-billing" data-project-panel>
    @php
        $payableLabel = 'Outstanding on Issued Invoices';
    @endphp
    <div class="billing-page-heading">
        <h2>Invoices and payments</h2>
        <p>Review issued invoices, approved work, and payment history.</p>
    </div>

    <section class="billing-overview" aria-label="Project financial summary">
        <div class="billing-overview__payable" data-currently-payable>
            <div class="billing-overview__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18m-14 5h4"/></svg>
            </div>
            <dl>
                <dt>{{ $payableLabel }}</dt>
                <dd>{{ \App\Services\Estimates\EstimateDisplay::currency($financial['figures'][$payableLabel]) }}</dd>
            </dl>
            <p>Amount payable now</p>
        </div>
        <dl class="billing-overview__metrics">
            @foreach ($financial['figures'] as $label => $amount)
                @continue($label === $payableLabel)
                <div class="billing-overview__metric @if($loop->last) billing-overview__metric--remaining @endif">
                    <dt>{{ $label }}</dt>
                    <dd>{{ \App\Services\Estimates\EstimateDisplay::currency($amount) }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    <section class="billing-invoices" aria-labelledby="billing-invoices-title">
        <div class="billing-invoices__heading">
            <h3 id="billing-invoices-title">Project invoices</h3>
            <span class="billing-caption">{{ $invoices->total() }} {{ Str::plural('invoice', $invoices->total()) }}</span>
        </div>

        @if ($staff && $project->status !== 'cancelled')
            @if (collect($financial['sources'])->contains(fn ($source) => \App\Services\ProjectFinance::money($source['available'])->isPositive()))
                <details class="billing-create" @if(old('billing_form') === 'invoice-create') open @endif>
                    <summary class="billing-disclosure">
                        <span>
                            <strong>Create invoice</strong>
                            <small>Allocate approved work to a new invoice.</small>
                        </span>
                    </summary>
                    <div class="billing-editor">
                        @include('admin.pages.partials.project_invoice_form', ['draft' => null, 'sources' => $financial['sources']])
                    </div>
                </details>
            @else
                <p class="billing-caption">All approved work is already allocated to issued or draft invoices.</p>
            @endif
        @endif

        @forelse ($invoices as $invoice)
            @php
                $sent = $invoice->status === 'sent';
                $draft = $invoice->status === 'draft';
                $paid = $invoice->netPaid();
                $balance = $invoice->balance($paid);
                $outstanding = $sent && $balance->isPositive();
                $attempt = $invoice->payments->first(fn ($payment) => $payment->provider !== 'manual' && in_array($payment->status, \App\Models\ProjectPayment::OPEN_STATUSES, true));
                $visiblePayments = $staff ? $invoice->payments : $invoice->payments->filter(fn ($payment) => $payment->provider !== 'manual' || $payment->status === 'refunded');
                $cardMinimum = \App\Services\ProjectCardPayments::MIN_AMOUNT;
                $cardMax = \Brick\Math\BigDecimal::min($balance, \App\Services\ProjectCardPayments::MAX_AMOUNT);
                $showCheckout = ! $staff && $outstanding;
                $canPay = $showCheckout && $balance->isGreaterThanOrEqualTo($cardMinimum)
                    && config('project_payments.stripe.key') && config('project_payments.stripe.secret');
                $canEditDraft = $staff && $draft && $project->status !== 'cancelled';
                $canCancel = $staff && $invoice->status !== 'cancelled' && ! $attempt && ! $paid->isPositive();
            @endphp
            <article @class(['billing-invoice', 'billing-invoice--outstanding' => $outstanding]) id="invoice-{{ $invoice->id }}" aria-labelledby="invoice-title-{{ $invoice->id }}">
                <header class="billing-invoice__header">
                    <div class="billing-invoice__identity">
                        <span class="billing-invoice__icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M7 3h7l5 5v12a1 1 0 0 1-1 1H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M14 3v5h5M9 12h6m-6 4h6"/></svg></span>
                        <div>
                            <h4 id="invoice-title-{{ $invoice->id }}">{{ Str::headline($invoice->invoice_type) }} invoice #{{ $invoice->id }}</h4>
                            <div class="billing-invoice__dates">
                                <span>Due <time datetime="{{ $invoice->due_date->toDateString() }}">{{ $invoice->due_date->format('M j, Y') }}</time></span>
                                @if ($invoice->issued_at)<span>Issued <time datetime="{{ $invoice->issued_at->toDateString() }}">{{ $invoice->issued_at->format('M j, Y') }}</time></span>@endif
                            </div>
                        </div>
                    </div>
                    <div class="billing-invoice__summary">
                        <div class="billing-invoice__badges">
                            <span class="chip {{ $sent ? 'chip--blue' : ($draft ? 'status--draft' : 'status--declined') }}">{{ $sent ? 'Issued' : Str::headline($invoice->status) }}</span>
                            @if ($sent)<span class="chip {{ $outstanding ? 'chip--warning' : 'status--approved' }}">{{ $invoice->paymentStatus($paid) }}</span>@endif
                            @if ($invoice->overdue($paid))<span class="chip chip--danger">Overdue</span>@endif
                        </div>
                        <dl class="billing-invoice__amount">
                            <dt>{{ $outstanding ? 'Outstanding on this invoice' : 'Invoice total' }}</dt>
                            <dd>{{ \App\Services\Estimates\EstimateDisplay::currency($outstanding ? (string) $balance : $invoice->total) }}</dd>
                        </dl>
                    </div>
                </header>

                <div @class(['billing-invoice__body', 'billing-invoice__body--checkout' => $showCheckout])>
                    <div class="billing-invoice__records">
                        <details class="billing-breakdown" @if($outstanding) open @endif>
                            <summary class="billing-disclosure">
                                <span><strong>Invoice breakdown</strong><small>{{ count($invoice->lines) }} {{ Str::plural('line item', count($invoice->lines)) }}</small></span>
                            </summary>
                            <dl class="billing-breakdown__items">
                                @foreach ($invoice->lines as $line)
                                    <div><dt>{{ $line['description'] }}</dt><dd>{{ \App\Services\Estimates\EstimateDisplay::currency($line['amount']) }}</dd></div>
                                @endforeach
                            </dl>
                            <dl class="billing-breakdown__totals">
                                <div><dt>Invoice total</dt><dd>{{ \App\Services\Estimates\EstimateDisplay::currency($invoice->total) }}</dd></div>
                                @if ($sent)<div><dt>Net paid</dt><dd>{{ \App\Services\Estimates\EstimateDisplay::currency((string) $paid) }}</dd></div>@endif
                            </dl>
                        </details>

                        @if ($visiblePayments->isNotEmpty())
                            <details class="billing-invoice__history">
                                <summary class="billing-disclosure"><strong>Payment and refund history</strong></summary>
                                <dl class="billing-breakdown__items">
                                    @foreach ($visiblePayments as $payment)
                                        <div>
                                            <dt>
                                                @if ($payment->status === 'refunded')
                                                    Refund
                                                @elseif ($payment->provider === 'manual')
                                                    External record · Unverified
                                                @else
                                                    {{ $payment->method ?? 'Card' }} · {{ Str::headline($payment->status) }}
                                                @endif
                                                @if ($payment->received_on)<small>{{ $payment->received_on->format('M j, Y') }}</small>@endif
                                                @if ($staff && $payment->external_reference)<small>{{ $payment->external_reference }}</small>@endif
                                                @if ($staff && $payment->status === 'refunded' && $payment->refund_reason)<small>{{ $payment->refund_reason }}</small>@endif
                                            </dt>
                                            <dd>{{ $payment->status === 'refunded' ? '−' : '' }}{{ \App\Services\Estimates\EstimateDisplay::currency($payment->amount) }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                            </details>
                        @endif
                    </div>

                    @if ($showCheckout || $attempt)
                        <section class="billing-checkout" aria-labelledby="checkout-title-{{ $invoice->id }}">
                            <div class="billing-checkout__heading">
                                <h5 id="checkout-title-{{ $invoice->id }}">{{ $showCheckout ? 'Card payment' : 'Card attempt' }}</h5>
                                @if ($canPay)
                                    <span class="billing-checkout__secure">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
                                        Powered by Stripe
                                    </span>
                                @endif
                            </div>
                            @if ($attempt)
                                <div class="billing-checkout__attempt">
                                    <span class="chip {{ $attempt->status === 'failed' ? 'chip--danger' : 'chip--warning' }}">{{ Str::headline($attempt->status) }}</span>
                                    <span>{{ \App\Services\Estimates\EstimateDisplay::currency($attempt->amount) }} card attempt</span>
                                </div>
                            @endif
                            @if ($canPay)
                                <form class="billing-checkout__form" method="POST" data-stripe-payment
                                    data-key="{{ config('project_payments.stripe.key') }}" data-verify-url="{{ route('projects.payment.verify', [$project, $invoice]) }}"
                                    action="{{ route('projects.payment.start', [$project, $invoice]) }}">
                                    @csrf
                                    <input type="hidden" name="reference" value="{{ $attempt?->reference ?? Str::uuid() }}">
                                    <div>
                                        <label class="label" for="payment-amount-{{ $invoice->id }}">Amount to pay</label>
                                        <div class="billing-checkout__currency">
                                            <span aria-hidden="true">$</span>
                                            <input class="input" id="payment-amount-{{ $invoice->id }}" name="amount" type="number" inputmode="decimal"
                                                required min="{{ $cardMinimum }}" max="{{ $cardMax }}" step="0.01" aria-describedby="payment-currency-{{ $invoice->id }}"
                                                value="{{ $attempt?->amount ?? (string) $cardMax }}" @readonly($attempt)>
                                            <span id="payment-currency-{{ $invoice->id }}">USD</span>
                                        </div>
                                    </div>
                                    <button class="btn btn--primary billing-checkout__primary" type="button" data-prepare-payment>
                                        {{ match ($attempt?->status) { 'failed' => 'Retry payment', 'pending' => 'Resume payment', default => 'Pay now' } }}
                                    </button>
                                    <div data-payment-fields hidden>
                                        <div class="label" id="stripe-card-label-{{ $invoice->id }}">Card details</div>
                                        <div class="billing-checkout__stripe" data-stripe-card aria-labelledby="stripe-card-label-{{ $invoice->id }}"></div>
                                        <div class="billing-checkout__actions">
                                            <button class="btn btn--primary billing-checkout__primary" type="submit" data-confirm-payment>Confirm payment</button>
                                            @unless ($attempt)<button class="btn btn--ghost" type="button" data-check-payment>Check payment status</button>@endunless
                                        </div>
                                    </div>
                                    <p role="status" aria-live="polite" data-payment-feedback hidden></p>
                                </form>
                            @elseif ($showCheckout)
                                <p class="billing-caption">{{ $balance->isLessThan($cardMinimum) ? 'The remaining balance is below the $0.50 card minimum. Contact BidFreq for assistance.' : 'Card payment is currently unavailable.' }}</p>
                            @endif
                            @if ($attempt)
                                <div class="billing-checkout__tools">
                                    <form method="POST" action="{{ route($staff ? 'admin.projects.payment.verify' : 'projects.payment.verify', [$project, $invoice]) }}">
                                        @csrf
                                        <button type="submit" class="btn btn--secondary btn--sm" data-loading-text="Checking payment…">Check payment status</button>
                                    </form>
                                    <form method="POST" action="{{ route($staff ? 'admin.projects.payment.cancel' : 'projects.payment.cancel', [$project, $invoice]) }}">
                                        @csrf
                                        <button type="submit" class="btn btn--ghost btn--sm" data-loading-text="Clearing attempt…">Clear card attempt</button>
                                    </form>
                                </div>
                            @endif
                        </section>
                    @endif
                </div>

                @if ($canEditDraft || $canCancel)
                    <footer class="billing-invoice__admin">
                        @if ($canEditDraft)
                            <details @if(old('billing_form') === 'invoice-'.$invoice->id) open @endif>
                                <summary class="billing-disclosure"><strong>Edit or issue draft</strong></summary>
                                <div class="billing-editor">
                                    @include('admin.pages.partials.project_invoice_form', ['draft' => $invoice, 'sources' => $editAllocations[$invoice->id]])
                                </div>
                            </details>
                        @endif
                        @if ($canCancel)
                            <form method="POST" action="{{ route('admin.projects.invoice', [$project, $invoice]) }}">
                                @csrf
                                <input type="hidden" name="revision" value="{{ $invoice->revision }}">
                                <button type="submit" class="btn btn--danger-outline btn--sm" name="status" value="cancelled"
                                    data-confirm="{{ $sent ? 'Cancel this issued invoice?' : 'Cancel this invoice draft?' }}" data-loading-text="Cancelling invoice…">
                                    Cancel {{ $sent ? 'invoice' : 'draft' }}
                                </button>
                            </form>
                        @endif
                    </footer>
                @endif
            </article>
        @empty
            <p class="billing-empty">{{ $staff ? 'No invoices have been created.' : 'No invoices have been issued.' }}</p>
        @endforelse
        @include('admin.library.pagination', ['pages' => $invoices])
    </section>
</section>

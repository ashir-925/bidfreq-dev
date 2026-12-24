@php
    $formKey = $refund ? 'refund-'.$refund->id : 'refund-create-'.$invoice->id;
    $showErrors = old('billing_form') === $formKey;
@endphp
<details class="billing-refund" @if($showErrors) open @endif>
    <summary class="btn btn--ghost btn--sm">{{ $refund ? 'Edit refund details' : 'Record an external refund' }}</summary>
    <form method="POST" class="mt-4 billing-form" action="{{ $refund ? route('admin.projects.refund', [$project, $invoice, $refund]) : route('admin.projects.payment', [$project, $invoice]) }}">
        @csrf
        <input type="hidden" name="billing_form" value="{{ $formKey }}">
        @if ($refund)
            @method('PATCH')
        @else
            <input type="hidden" name="reference" value="{{ $showErrors ? old('reference', Str::uuid()) : Str::uuid() }}">
            <input type="hidden" name="status" value="refunded">
            <p class="text-muted">Record a refund already processed outside BidFreq. Refundable now {{ \App\Services\Estimates\EstimateDisplay::currency((string) $paid) }}.</p>
            <label class="label">Refund amount (USD)
                <input class="input" name="amount" type="number" step="0.01" min="0.01" max="{{ $paid }}" required value="{{ $showErrors ? old('amount') : '' }}">
                @if($showErrors) @include('shared.auth-field-error', ['name' => 'amount']) @endif
            </label>
        @endif
        <div class="form-row">
            <label class="label">Refund date
                <input class="input" name="received_on" type="date" required max="{{ today()->toDateString() }}" value="{{ $showErrors ? old('received_on') : ($refund?->received_on?->toDateString() ?? today()->toDateString()) }}">
                @if($showErrors) @include('shared.auth-field-error', ['name' => 'received_on']) @endif
            </label>
            <label class="label">Refund method
                <input class="input" name="method" maxlength="80" required value="{{ $showErrors ? old('method') : $refund?->method }}">
                @if($showErrors) @include('shared.auth-field-error', ['name' => 'method']) @endif
            </label>
        </div>
        <label class="label">External refund reference
            <input class="input" name="external_reference" maxlength="150" required value="{{ $showErrors ? old('external_reference') : $refund?->external_reference }}">
            @if($showErrors) @include('shared.auth-field-error', ['name' => 'external_reference']) @endif
        </label>
        <label class="label">Reason (staff only)
            <textarea class="textarea" name="refund_reason" maxlength="1000" required rows="2">{{ $showErrors ? old('refund_reason') : $refund?->refund_reason }}</textarea>
            @if($showErrors) @include('shared.auth-field-error', ['name' => 'refund_reason']) @endif
        </label>
        @if($showErrors) @include('shared.auth-field-error', ['name' => 'billing']) @endif
        <button class="btn btn--secondary btn--sm" type="submit" data-loading-text="Saving refund…">{{ $refund ? 'Save refund details' : 'Record refund' }}</button>
    </form>
</details>

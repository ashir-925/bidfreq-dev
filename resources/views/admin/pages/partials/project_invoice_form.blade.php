@php
    $editing = $draft !== null;
    $formKey = $editing ? 'invoice-'.$draft->id : 'invoice-create';
    $showErrors = old('billing_form') === $formKey;
    $amounts = collect($draft?->lines ?? [])->mapWithKeys(fn ($line) => [\App\Services\ProjectFinance::sourceKey($line) => $line['amount']]);
@endphp
<form method="POST" action="{{ route('admin.projects.invoice', $editing ? [$project, $draft] : $project) }}" class="mt-4 billing-form">
    @csrf
    <input type="hidden" name="billing_form" value="{{ $formKey }}">
    @if ($editing)
        <input type="hidden" name="revision" value="{{ $showErrors ? old('revision', $draft->revision) : $draft->revision }}">
    @else
        <input type="hidden" name="reference" value="{{ $showErrors ? old('reference', Str::uuid()) : Str::uuid() }}">
    @endif
    <label class="label billing-date">
        Due date
        <input class="input" name="due_date" type="date" value="{{ $showErrors ? old('due_date') : $draft?->due_date?->toDateString() }}" required>
        @if($showErrors) @include('shared.auth-field-error', ['name' => 'due_date']) @endif
    </label>
    <fieldset class="billing-allocations">
        <legend class="label">Allocate to approved work (USD)</legend>
        <p class="text-muted">Enter the amount to invoice for each selected item. Draft allocations reserve the amounts until issued or cancelled.</p>
        @foreach ($sources as $key => $source)
            @if (\App\Services\ProjectFinance::money($source['available'])->isPositive() || $amounts->has($key))
                <label class="billing-allocation">
                    <span class="label">{{ $source['title'] }}<small>Available {{ \App\Services\Estimates\EstimateDisplay::currency($source['available']) }}</small></span>
                    <input class="input" name="allocations[{{ $key }}]" type="number" min="0.01" max="{{ $source['available'] }}" step="0.01" inputmode="decimal"
                        value="{{ $showErrors ? old('allocations.'.$key) : $amounts->get($key) }}" placeholder="0.00">
                    @if($showErrors) @include('shared.auth-field-error', ['name' => 'allocations.'.$key]) @endif
                </label>
            @endif
        @endforeach
    </fieldset>
    @if($showErrors) @include('shared.auth-field-error', ['name' => 'billing']) @endif
    <div class="page-header__actions billing-actions">
        <button class="btn btn--secondary btn--sm" type="submit" name="status" value="draft" data-loading-text="Saving draft…">Save draft</button>
        <button class="btn btn--primary btn--sm" type="submit" name="status" value="sent" data-confirm="Issue this invoice to the customer using the entered allocations?" data-loading-text="Issuing invoice…">Issue invoice</button>
    </div>
</form>

@php
    $value = static function ($field, $default = null) use ($row) {
        $value = array_key_exists($field, $row) ? $row[$field] : $default;
        return is_scalar($value) ? $value : '';
    };
    $kind = $value('pricing_kind', $line?->pricing_kind ?? 'library');
    $custom = $kind === 'custom';
    $quantity = $line?->quantity === null ? '' : \App\Services\Estimates\EstimateDisplay::quantity($line->quantity);
    $quote = isset($snapshotRate) ? str_starts_with((string) $snapshotRate, 'Quote by scope') : $line?->task?->pricing_mode === 'quote_by_scope';
    $showRate = $line?->pricing_kind === 'custom' || $line?->override_reason || $quote;
    $rate = $showRate && $line?->rate !== null ? \App\Services\Estimates\EstimateDisplay::quantity($line->rate) : '';
@endphp
@if ($line)
    <input type="hidden" name="lines[{{ $i }}][line_id]" value="{{ $line->id }}" data-review-field="line_id">
@endif
<label class="form-group">
    <span class="label">Pricing source</span>
    <select class="input" name="lines[{{ $i }}][pricing_kind]" data-review-field="pricing_kind">
        <option value="library" @selected(!$custom)>Pricing Library task</option>
        <option value="custom" @selected($custom)>Custom estimate item</option>
    </select>
    @include('shared.auth-field-error', ['name' => "lines.$i.pricing_kind"])
</label>
<div class="form-group" data-show-pricing="library" @if($custom) hidden @endif>
    <span class="label">Pricing Library task</span>
    <input type="hidden" aria-label="Pricing Library task" name="lines[{{ $i }}][task_id]" data-review-field="task_id" value="{{ $value('task_id', $line?->task_id) }}">
    @include('shared.auth-field-error', ['name' => "lines.$i.task_id"])
</div>
<label class="form-group" data-show-pricing="custom" @unless($custom) hidden @endunless>
    <span class="label">Repair description</span>
    <input class="input" name="lines[{{ $i }}][description]" data-review-field="description" maxlength="255"
           value="{{ $value('description', $custom ? $line?->name : '') }}">
    @include('shared.auth-field-error', ['name' => "lines.$i.description"])
</label>
<label class="form-group" data-show-pricing="custom" @unless($custom) hidden @endunless>
    <span class="label">Unit</span>
    <input class="input" name="lines[{{ $i }}][unit]" data-review-field="unit" maxlength="100"
           placeholder="e.g. each, hour, sq ft" value="{{ $value('unit', $custom ? $line?->unit : '') }}">
    @include('shared.auth-field-error', ['name' => "lines.$i.unit"])
</label>
<label class="form-group">
    <span class="label">Area or scope (optional)</span>
    <input class="input" name="lines[{{ $i }}][scope]" data-review-field="scope" maxlength="150"
           placeholder="e.g. Upstairs bathroom" value="{{ $value('scope', $line?->scope) }}">
    @include('shared.auth-field-error', ['name' => "lines.$i.scope"])
</label>
<label class="form-group">
    <span class="label">Quantity</span>
    <input class="input" name="lines[{{ $i }}][quantity]" data-review-field="quantity" inputmode="decimal" value="{{ $value('quantity', $quantity) }}">
    @include('shared.auth-field-error', ['name' => "lines.$i.quantity"])
</label>
<label class="form-group">
    <span class="label" data-rate-label>{{ $custom ? 'Unit rate (USD)' : 'Admin rate (USD)' }}</span>
    <input class="input" name="lines[{{ $i }}][rate]" data-review-field="rate" inputmode="decimal" value="{{ $value('rate', $rate) }}">
    @include('shared.auth-field-error', ['name' => "lines.$i.rate"])
</label>
<label class="form-group" data-show-pricing="library" @if($custom) hidden @endif>
    <span class="label">Rate override reason</span>
    <input class="input" name="lines[{{ $i }}][override_reason]" data-review-field="override_reason" maxlength="1000" value="{{ $value('override_reason', $line?->override_reason) }}">
    @include('shared.auth-field-error', ['name' => "lines.$i.override_reason"])
</label>
<p class="text-muted review-line-help" data-show-pricing="library" @if($custom) hidden @endif>
    Leave Admin rate blank to use the Library rate. Enter an Admin rate for a quote-by-scope task. Give a reason when replacing a Library rate.
</p>
<div class="review-line-help" data-show-pricing="custom" @unless($custom) hidden @endunless>
    <span class="text-muted">Line total preview</span>
    <output data-line-total data-flagged="{{ $line && $line->flags !== [] ? 'true' : 'false' }}">
        {{ \App\Services\Estimates\EstimateDisplay::currency($line?->line_total) }}
    </output>
</div>
<div class="review-line-checks">
    <label class="review-check">
        <input type="checkbox" name="lines[{{ $i }}][confirmed]" data-review-field="confirmed" value="1" @checked($value('confirmed'))>
        <span data-confirmation-label>{{ $custom ? 'Confirm unit and quantity' : 'Confirm Library unit and quantity' }}</span>
    </label>
    @unless ($line?->published_task_id)
        <label class="review-check" data-show-pricing="custom" @unless($custom) hidden @endunless>
            <input type="checkbox" name="lines[{{ $i }}][publish]" data-review-field="publish" value="1" @checked($value('publish'))>
            Also save this item to the BidFreq Pricing Library for future use.
        </label>
    @endunless
    @if ($line)
        <label class="review-check">
            <input type="checkbox" name="lines[{{ $i }}][exclude]" data-review-field="exclude" value="1" @checked($value('exclude'))>
            Exclude from this estimate
        </label>
    @else
        <button class="btn btn--ghost btn--sm" type="button" data-remove-line>Remove new line</button>
    @endif
</div>
@if ($line)
    <div class="review-line-help workspace-fields workspace-exclusion" data-exclusion-fields @unless($value('exclude')) hidden @endunless>
        <label class="form-group">
            <span class="label">Exclusion reason</span>
            <select class="input" name="lines[{{ $i }}][exclusion_reason]" data-review-field="exclusion_reason">
                <option value="">Choose a reason</option>
                @foreach (\App\Services\Estimates\EstimateReview::EXCLUSION_REASONS as $reason => $label)
                    <option value="{{ $reason }}" @selected($value('exclusion_reason') === $reason)>{{ $label }}</option>
                @endforeach
            </select>
            @include('shared.auth-field-error', ['name' => "lines.$i.exclusion_reason"])
        </label>
        <label class="form-group">
            <span class="label" data-exclusion-note-label>Explanation {{ $value('exclusion_reason') === 'other' ? '(required)' : '(optional)' }}</span>
            <textarea class="input" name="lines[{{ $i }}][exclusion_note]" data-review-field="exclusion_note" maxlength="1000" rows="2">{{ $value('exclusion_note') }}</textarea>
            @include('shared.auth-field-error', ['name' => "lines.$i.exclusion_note"])
        </label>
        <p class="text-muted">Only staff can see the reason. The customer estimate omits this item when you save.</p>
    </div>
@endif
@include('shared.auth-field-error', ['name' => "lines.$i.confirmed"])
@include('shared.auth-field-error', ['name' => "lines.$i.line_id"])

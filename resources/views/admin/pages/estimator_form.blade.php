<form class="workspace-fields estimator-editor" method="POST" action="{{ $estimator ? route('admin.estimators.update', $estimator) : route('admin.estimators.store') }}">
    @csrf
    @if ($estimator) @method('PATCH') @endif
    <div class="estimator-editor__fields">
        <label class="label">Name
            <input class="input" name="name" autocomplete="name" maxlength="150" value="{{ old('name', $estimator?->name) }}" required>
            @include('shared.auth-field-error', ['name' => 'name'])
        </label>
        <label class="label">Email
            <input class="input" type="email" name="email" autocomplete="email" maxlength="255" value="{{ old('email', $estimator?->email) }}" required>
            @include('shared.auth-field-error', ['name' => 'email'])
        </label>
        <label class="label">Phone
            <input class="input" type="tel" name="phone" autocomplete="tel" maxlength="40" value="{{ old('phone', $estimator?->phone) }}" required>
            @include('shared.auth-field-error', ['name' => 'phone'])
        </label>
        <label class="label">Availability
            <select class="select" name="active">
                <option value="1" @selected(old('active', $estimator?->active ?? true))>Active</option>
                <option value="0" @selected(! old('active', $estimator?->active ?? true))>Inactive</option>
            </select>
            @include('shared.auth-field-error', ['name' => 'active'])
        </label>
    </div>
    <div class="workspace-action-row"><button class="btn btn--primary" type="submit" data-loading-text="Saving estimator…">Save estimator</button></div>
</form>

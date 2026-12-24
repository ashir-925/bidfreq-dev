<span class="avatar {{ $avatarClass }}" aria-hidden="true">
    @if ($avatarAccount->profile_photo_path)
        <img src="{{ route('profile.photo') }}" alt="">
    @else
        {{ Str::upper(Str::substr($avatarAccount->first_name, 0, 1).Str::substr($avatarAccount->last_name, 0, 1)) }}
    @endif
</span>

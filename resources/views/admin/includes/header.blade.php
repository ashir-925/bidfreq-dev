 <header class="topbar">
      <button class="topbar__toggle" id="navToggle" type="button" aria-label="Toggle navigation" aria-controls="panel-navigation">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
      </button>

      <form class="topbar__search" method="GET" action="{{ route('admin.estimates') }}" role="search">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
        <input type="hidden" name="view" value="all">
        <input type="search" name="property" maxlength="100" placeholder="Find estimates by ID, address, or customer" aria-label="Search estimates">
      </form>

      <div class="topbar__spacer"></div>

      <div class="topbar__actions">
        <button class="icon-btn tooltip" data-tip="Help" aria-label="Help">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </button>
        <a href="{{ route('admin.notifications') }}" class="icon-btn tooltip" data-tip="Notifications" aria-label="Notifications">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
          <span class="icon-btn__dot"></span>
        </a>
        <div class="divider--vertical"></div>
        @php($adminAccount = auth()->user())
        <div class="user-chip topbar__account">
          <div class="avatar avatar--sm" aria-hidden="true">
            @if ($adminAccount->profile_photo_path)
              <img class="topbar__account-photo" src="{{ route('admin.profile.photo') }}" alt="">
            @else
              {{ Str::upper(Str::substr($adminAccount->first_name, 0, 1).Str::substr($adminAccount->last_name, 0, 1)) }}
            @endif
          </div>
          <div class="user-chip__meta">
            <span class="user-chip__name" title="{{ $adminAccount->name }}">{{ $adminAccount->name }}</span>
          </div>
        </div>
      </div>
    </header>

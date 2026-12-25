<section class="card" aria-labelledby="activity-heading">
    <div class="card__header">
        <h2 class="card__title" id="activity-heading">Recent activity</h2>
        <a class="btn btn--ghost btn--sm" href="{{ route($staff ? 'admin.notifications' : 'notifications') }}">Notifications</a>
    </div>
    <div class="card__body workspace-list">
        @forelse ($activity as $notice)
            <div class="workspace-list__row">
                <div>
                    <a class="workspace-list__title" href="{{ $notice->link }}">{{ $notice->title }}</a>
                    <p class="text-muted">{{ $notice->message }}</p>
                </div>
                <time class="text-muted" datetime="{{ $notice->created_at->toIso8601String() }}">{{ $notice->created_at->format('M j') }}</time>
            </div>
        @empty
            <p class="workspace-empty text-muted">New estimate, Project, and invoice updates will appear here.</p>
        @endforelse
    </div>
</section>

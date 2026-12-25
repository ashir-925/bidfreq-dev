<section class="card" aria-labelledby="dashboard-invoices-heading">
    <div class="card__header">
        <h2 class="card__title" id="dashboard-invoices-heading">Recent issued invoices</h2>
    </div>
    <div class="card__body workspace-list">
        @forelse ($billing['recent'] as $invoice)
            @php($netPaid = $invoice->netPaid())
            <div class="workspace-list__row">
                <div>
                    <a class="workspace-list__title" href="{{ route($staff ? 'admin.projects.show' : 'project-detail', ['project' => $invoice->project, 'invoice' => $invoice->id]) }}#invoice-{{ $invoice->id }}">Invoice #{{ $invoice->id }}</a>
                    <p class="text-muted">{{ $invoice->project->address }} · Due {{ $invoice->due_date->format('M j') }}</p>
                </div>
                <div class="workspace-list__end">
                    <strong>{{ \App\Services\Estimates\EstimateDisplay::currency((string) $invoice->balance($netPaid)) }} due</strong>
                    <span class="text-muted">{{ $invoice->paymentStatus($netPaid) }}</span>
                </div>
            </div>
        @empty
            <p class="workspace-empty text-muted">Issued invoices will appear here.</p>
        @endforelse
    </div>
</section>

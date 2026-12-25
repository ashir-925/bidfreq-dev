<?php

namespace App\Http\Controllers;

use App\Models\{Project, ProjectInvoice, ProjectPayment};
use App\Services\ProjectFinance;
use App\Support\ProjectBillingLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Gate};
use Illuminate\Validation\ValidationException;
use Throwable;

class ProjectBillingController extends Controller
{
    public const MONEY = ['required', 'numeric', 'gt:0', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'];
    private const OPTIONAL_MONEY = ['nullable', 'numeric', 'gt:0', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'];

    public function __construct(private ProjectFinance $finance) {}

    public function invoice(Request $request, Project $project, ?ProjectInvoice $invoice = null)
    {
        Gate::authorize('manage', Project::class);
        $editing = $invoice?->exists ?? false;
        abort_if($editing && (int) $invoice->project_id !== $project->id, 404);
        $data = $request->validate([
            'status' => 'required|in:draft,sent,cancelled',
            'due_date' => $editing ? 'nullable|date_format:Y-m-d' : 'required|date_format:Y-m-d',
            'invoice_type' => 'nullable|in:initial,additional,final,installment',
            'reference' => $editing ? 'nullable|uuid' : 'required|uuid',
            'revision' => $editing ? 'required|integer|min:0' : 'prohibited',
            'allocations' => 'nullable|array|max:101',
            'allocations.*' => self::OPTIONAL_MONEY,
            'initial_amount' => self::OPTIONAL_MONEY,
            'orders' => 'nullable|array|list|max:100',
            'orders.*' => 'integer|distinct|min:1',
        ]);

        return $this->mutate($request, $project, function (Project $current) use ($invoice, $data, $editing) {
            if ($editing) {
                return $this->changeInvoice($current, $current->invoices()->with('payments')->findOrFail($invoice->id), $data);
            }

            $reference = strtolower($data['reference']);
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            $existing = ProjectInvoice::where('reference', $reference)->first();
            if ($existing) {
                if ($existing->project_id !== $current->id || ($existing->creation_hash !== null && $existing->creation_hash !== $hash)) {
                    $this->invalid('This invoice reference has already been used. Reload before creating a new invoice.');
                }
                return null;
            }
            if ($current->status === 'cancelled' || $data['status'] === 'cancelled') {
                $this->invalid('New invoices require an active or completed project.');
            }

            $type = $data['invoice_type'] ?? 'installment';
            $allocation = $this->allocations($current, $data);
            $created = $current->invoices()->create($allocation + [
                'reference' => $reference, 'creation_hash' => $hash, 'invoice_type' => $type,
                'status' => $data['status'], 'due_date' => $data['due_date'], 'issued_at' => $data['status'] === 'sent' ? now() : null,
            ]);

            return ['invoice_created', ['invoice_id' => $created->id, 'invoice_reference' => $reference, 'after' => $this->invoiceSnapshot($created)]];
        });
    }

    private function changeInvoice(Project $project, ProjectInvoice $invoice, array $data): ?array
    {
        if ($invoice->revision !== (int) $data['revision']) {
            $this->invalid('This invoice changed. Reload before making another change.');
        }
        $status = $data['status'];
        $before = $this->invoiceSnapshot($invoice);
        if ($invoice->status === 'cancelled' || ($invoice->status === 'sent' && $status === 'draft')) {
            $this->invalid('This invoice cannot move to the selected status.');
        }
        if ($status === 'cancelled') {
            if ($invoice->netPaid()->isPositive() || $this->openAttempt($invoice)) {
                $this->invalid('Resolve existing payments and card attempts before cancelling this invoice.');
            }
            $action = 'invoice_cancelled';
        } elseif ($invoice->status === 'sent') {
            if (isset($data['allocations']) || isset($data['initial_amount']) || isset($data['orders'])
                || (isset($data['due_date']) && $data['due_date'] !== $invoice->due_date->toDateString())) {
                $this->invalid('An issued invoice’s due date and allocations are locked.');
            }
            return null;
        } else {
            if ($project->status === 'cancelled') {
                $this->invalid('A cancelled project cannot issue or edit a draft invoice.');
            }
            $allocation = $this->allocations($project, $data, $invoice);
            $invoice->fill($allocation + ['due_date' => $data['due_date'] ?? $invoice->due_date]);
            $action = $status === 'sent' ? 'invoice_issued' : 'invoice_edited';
            if ($status === 'sent') {
                $invoice->issued_at = now();
            }
        }
        $invoice->status = $status;
        if (! $invoice->isDirty()) {
            return null;
        }
        $invoice->revision++;
        $invoice->save();

        return [$action, [
            'invoice_id' => $invoice->id, 'invoice_reference' => $invoice->reference,
            'before' => $before, 'after' => $this->invoiceSnapshot($invoice),
        ]];
    }

    private function allocations(Project $project, array $data, ?ProjectInvoice $draft = null): array
    {
        $sources = $this->finance->snapshot($project, $draft?->id, includePayments: false)['sources'];
        $requested = $data['allocations'] ?? [];
        if (! array_key_exists('allocations', $data)) {
            if (isset($data['initial_amount'])) {
                $requested['estimate'] = $data['initial_amount'];
            }
            foreach ($data['orders'] ?? [] as $order) {
                $key = 'order:'.$order;
                $requested[$key] = $sources[$key]['available'] ?? '0.00';
            }
            if ($requested === [] && $draft) {
                foreach ($draft->lines as $line) {
                    $requested[ProjectFinance::sourceKey($line)] = $line['amount'];
                }
            }
        }

        $lines = [];
        $total = ProjectFinance::money();
        foreach ($requested as $key => $value) {
            if ($value === null) {
                continue;
            }
            $amount = ProjectFinance::money($value);
            if (! isset($sources[$key]) || ! $amount->isPositive() || $amount->isGreaterThan($sources[$key]['available'])) {
                $this->invalid('Allocate a positive amount within the available approved value for each item.');
            }
            $line = ['source' => 'estimate', 'description' => 'Installment of accepted estimate', 'amount' => (string) $amount];
            if ($key !== 'estimate') {
                $line = ['source' => 'order', 'order_id' => (int) substr($key, strlen('order:')),
                    'description' => $sources[$key]['title'], 'amount' => (string) $amount];
            }
            $lines[] = $line;
            $total = $total->plus($amount);
        }
        if (! $total->isPositive()) {
            $this->invalid('Enter an amount for at least one approved work item.');
        }

        return ['lines' => $lines, 'total' => (string) $total];
    }

    // Retained for reference. Refund recording and editing are disabled in the web application.
    private function record(Request $request, Project $project, ProjectInvoice $invoice)
    {
        Gate::authorize('manage', Project::class);
        abort_unless((int) $invoice->project_id === $project->id, 404);
        $data = $request->validate($this->refundRules() + [
            'amount' => self::MONEY, 'reference' => 'required|uuid', 'status' => 'required|in:refunded',
        ]);
        $staffId = $request->user()->id;
        return $this->mutate($request, $project, function (Project $current) use ($invoice, $data, $staffId) {
            $invoice = $current->invoices()->with('payments')->findOrFail($invoice->id);
            $data['reference'] = strtolower($data['reference']);
            $recorded = ProjectPayment::where('reference', $data['reference'])->first();
            if ($recorded) {
                if ($recorded->project_invoice_id !== $invoice->id || $recorded->status !== 'refunded'
                    || ! ProjectFinance::money($data['amount'])->isEqualTo($recorded->amount)) {
                    $this->invalid('This refund reference has already been used.');
                }
                return null;
            }
            if ($invoice->status !== 'sent' || $this->openAttempt($invoice)
                || ProjectFinance::money($data['amount'])->isGreaterThan($invoice->netPaid())) {
                $this->invalid('Refunds must be recorded against an issued invoice, within its refundable amount, after resolving open card attempts.');
            }
            $this->checkRefundReference($invoice, $data['external_reference']);
            $refund = $invoice->payments()->create($data + ['provider' => 'manual', 'recorded_by' => $staffId]);

            return ['refund_recorded', [
                'invoice_id' => $invoice->id, 'payment_id' => $refund->id, 'payment_reference' => $refund->reference,
                'after' => $refund->only(['amount', 'status', 'received_on', 'method', 'external_reference', 'refund_reason', 'recorded_by']),
            ]];
        });
    }

    private function refundDetails(Request $request, Project $project, ProjectInvoice $invoice, ProjectPayment $payment)
    {
        Gate::authorize('manage', Project::class);
        abort_unless((int) $invoice->project_id === $project->id && (int) $payment->project_invoice_id === $invoice->id
            && $payment->provider === 'manual' && $payment->status === 'refunded', 404);
        $values = $request->validate($this->refundRules());

        return $this->mutate($request, $project, function () use ($invoice, $payment, $values) {
            $payment->refresh();
            $this->checkRefundReference($invoice, $values['external_reference'], $payment->id);
            $before = $payment->only(array_keys($values));
            $payment->fill($values);
            if (! $payment->isDirty()) {
                return null;
            }
            $payment->save();

            return ['refund_details_updated', [
                'invoice_id' => $invoice->id, 'payment_id' => $payment->id, 'payment_reference' => $payment->reference,
                'before' => $before, 'after' => $payment->only(array_keys($values)),
            ]];
        });
    }

    private function refundRules(): array
    {
        return [
            'received_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'method' => 'required|string|max:80', 'external_reference' => 'required|string|max:150',
            'refund_reason' => 'required|string|max:1000',
        ];
    }

    private function checkRefundReference(ProjectInvoice $invoice, string $reference, ?int $except = null): void
    {
        $refunds = $invoice->payments()->where('status', 'refunded')
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))->pluck('external_reference');
        if ($refunds->contains(fn ($value) => $value !== null && strcasecmp($value, $reference) === 0)) {
            $this->invalid('A refund with this external reference is already recorded on the invoice.');
        }
    }

    private function openAttempt(ProjectInvoice $invoice): bool
    {
        return $invoice->payments->contains(fn ($payment) => $payment->provider !== 'manual'
            && in_array($payment->status, ProjectPayment::OPEN_STATUSES, true));
    }

    private function invoiceSnapshot(ProjectInvoice $invoice): array
    {
        return $invoice->only(['status', 'due_date', 'lines', 'total', 'issued_at', 'revision']);
    }

    private function mutate(Request $request, Project $project, callable $mutation)
    {
        $context = ['project_id' => $project->id, 'actor_id' => $request->user()->id, 'route' => $request->route()?->getName()];
        try {
            $result = DB::transaction(function () use ($context, $project, $mutation) {
                $current = Project::lockForUpdate()->findOrFail($project->id);
                $result = $mutation($current);
                if ($result) {
                    [$action, $details] = $result;
                    $current->events()->create(['user_id' => $context['actor_id'], 'action' => $action, 'details' => $details]);
                }
                return $result;
            }, 3);
        } catch (ValidationException $exception) {
            ProjectBillingLog::record('billing.change_rejected', $context);
            throw $exception;
        } catch (Throwable $exception) {
            ProjectBillingLog::record('billing.change_failed', $context, $exception);
            return $request->expectsJson()
                ? response()->json(['message' => 'Could not save the billing record.'], 503)
                : back()->withInput()->with('error', 'Could not save the billing record.');
        }
        if ($result) {
            [$action, $details] = $result;
            ProjectBillingLog::record('billing.'.$action, $context + $details + ['status' => $details['after']['status'] ?? null]);
            if ($action === 'invoice_created' && $details['after']['status'] === 'sent') {
                ProjectBillingLog::record('billing.invoice_issued', $context + $details + ['trigger' => 'created_as_issued']);
            }
            $beforeStatus = $details['before']['status'] ?? null;
            $afterStatus = $details['after']['status'] ?? null;
            if (($beforeStatus !== $afterStatus && in_array('sent', [$beforeStatus, $afterStatus], true)) || $action === 'refund_recorded') {
                ProjectBillingLog::record('billing.project_summary_changed', $context + $details + ['trigger' => $action]);
            }
            $orderIds = collect([...($details['before']['lines'] ?? []), ...($details['after']['lines'] ?? [])])
                ->where('source', 'order')->pluck('order_id')->unique();
            foreach ($orderIds as $orderId) {
                ProjectBillingLog::record('billing.change_order_allocation_changed', $context + $details + [
                    'order_id' => $orderId, 'trigger' => $action, 'status' => $afterStatus,
                ]);
            }
        }

        return back()->with('status', 'Billing record saved.');
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['billing' => $message]);
    }
}

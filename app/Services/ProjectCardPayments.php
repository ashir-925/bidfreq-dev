<?php

namespace App\Services;

use App\Models\{Project, ProjectInvoice, ProjectPayment};
use App\Support\ProjectBillingLog;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ProjectCardPayments
{
    public const MIN_AMOUNT = '0.50';
    public const MAX_AMOUNT = '999999.99';

    public function __construct(private ProjectPaymentProvider $provider) {}

    public function start(Project $project, ProjectInvoice $invoice, string $reference, BigDecimal $amount, int $actor): string
    {
        $payment = DB::transaction(function () use ($project, $invoice, $reference, $amount) {
            Project::lockForUpdate()->findOrFail($project->id);
            $invoice->refresh()->load('payments');
            $known = ProjectPayment::where('reference', $reference)->first();
            $open = $invoice->payments->first(fn (ProjectPayment $record) => $record->provider !== 'manual'
                && in_array($record->status, ProjectPayment::OPEN_STATUSES, true));
            $balance = $invoice->balance();
            if ($invoice->status !== 'sent' || $amount->isGreaterThan($balance)
                || $amount->isLessThan(self::MIN_AMOUNT) || $amount->isGreaterThan(self::MAX_AMOUNT)
                || ($known && (! $open || ! $open->is($known)))
                || ($open && (! $amount->isEqualTo($open->amount) || $open->provider !== config('project_payments.provider')))) {
                throw ValidationException::withMessages(['amount' => 'Enter an amount within the issued invoice balance, or clear the existing attempt before changing the amount.']);
            }
            $remainder = $balance->minus($amount);
            if (! $open && $remainder->isPositive() && $remainder->isLessThan(self::MIN_AMOUNT)) {
                throw ValidationException::withMessages(['amount' => 'Pay the full balance or leave at least $0.50 for the next card payment.']);
            }

            return $open ?? $invoice->payments()->create([
                'reference' => $reference, 'provider' => config('project_payments.provider'), 'status' => 'pending',
                'amount' => (string) $amount,
            ]);
        }, 3);

        $context = $this->context($project, $invoice, $payment, $actor);
        try {
            $secret = DB::transaction(function () use ($project, $invoice, $payment) {
                Project::lockForUpdate()->findOrFail($project->id);
                $payment->refresh();
                if (! in_array($payment->status, ProjectPayment::OPEN_STATUSES, true) || $invoice->fresh()->status !== 'sent') {
                    throw ValidationException::withMessages(['amount' => 'This card attempt has changed. Reload before continuing.']);
                }
                // A provider may forget an old idempotency key. This attempt has no client secret until its provider ID is saved.
                if (! $payment->provider_id && $payment->created_at->lte(now()->subHours(23))) {
                    throw ValidationException::withMessages(['amount' => 'This unprepared attempt expired. Clear it before starting a new one.']);
                }
                $session = $this->provider->session($payment);
                if ($payment->provider_id !== null && $session['id'] !== $payment->provider_id) {
                    throw new RuntimeException('The provider returned a different payment identity.');
                }
                $payment->update(['provider_id' => $session['id']]);

                return $session['client_secret'];
            });
        } catch (Throwable $exception) {
            ProjectBillingLog::record('billing.payment_preparation_failed', $context, $exception);
            throw $exception;
        }
        ProjectBillingLog::record('billing.payment_prepared', $context);

        return $secret;
    }

    public function check(Project $project, ProjectInvoice $invoice, int $actor): string
    {
        $outcome = DB::transaction(function () use ($project, $invoice, $actor) {
            $project = Project::lockForUpdate()->findOrFail($project->id);
            $invoice->refresh();
            $payment = $this->attempts($invoice)->first();
            if (! $payment) {
                return ['status' => $invoice->payments()->where('provider', config('project_payments.provider'))->value('status') ?? 'none'];
            }
            if (! $payment->provider_id) {
                return ['status' => $payment->status];
            }
            $context = $this->context($project, $invoice, $payment, $actor);
            try {
                $verified = $this->provider->verify($payment);
                $status = $verified['status'];
                if ($verified['id'] !== $payment->provider_id
                    || ! in_array($status, ['completed', 'cancelled', ...ProjectPayment::OPEN_STATUSES], true)
                    || ($status === 'completed' && ($invoice->status !== 'sent' || ProjectFinance::money($payment->amount)->isGreaterThan($invoice->balance())))) {
                    throw new RuntimeException('The verified result did not reconcile with this invoice.');
                }
            } catch (Throwable $exception) {
                return ['exception' => $exception, 'context' => $context];
            }
            $before = $payment->status;
            $payment->fill([
                'status' => $status, 'method' => 'Card', 'received_on' => $status === 'completed' ? today() : null,
            ]);
            $payment->save();
            if ($before !== $status) {
                $project->events()->create(['user_id' => $actor, 'action' => 'card_payment_verified', 'details' => [
                    'invoice_id' => $invoice->id, 'payment_id' => $payment->id, 'payment_reference' => $payment->reference,
                    'before' => $before, 'after' => $status, 'trigger' => 'manual_check',
                ]]);
            }

            return ['status' => $status, 'context' => $context + ['previous_status' => $before, 'status' => $status]];
        });
        if (isset($outcome['exception'])) {
            ProjectBillingLog::record('billing.payment_verification_failed', $outcome['context'], $outcome['exception']);
            throw $outcome['exception'];
        }
        if (isset($outcome['context'])) {
            $context = $outcome['context'] + ['trigger' => 'manual_check'];
            ProjectBillingLog::record('billing.payment_verified', $context);
            if ($outcome['status'] === 'completed') {
                ProjectBillingLog::record('billing.project_summary_changed', $context);
            }
        }

        return $outcome['status'];
    }

    public function cancel(Project $project, ProjectInvoice $invoice, int $actor): void
    {
        $context = DB::transaction(function () use ($project, $invoice, $actor) {
            $project = Project::lockForUpdate()->findOrFail($project->id);
            $payment = $this->attempts($invoice)->first();
            if (! $payment) {
                return null;
            }
            if ($payment->provider_id) {
                $this->provider->cancel($payment);
            }
            $payment->update(['status' => 'cancelled']);
            $project->events()->create(['user_id' => $actor, 'action' => 'payment_attempt_cancelled', 'details' => [
                'invoice_id' => $invoice->id, 'payment_id' => $payment->id, 'payment_reference' => $payment->reference,
            ]]);

            return $this->context($project, $invoice, $payment, $actor);
        });
        if ($context) {
            ProjectBillingLog::record('billing.payment_cancelled', $context);
        }
    }

    private function attempts(ProjectInvoice $invoice)
    {
        return $invoice->payments()->where('provider', config('project_payments.provider'))->whereIn('status', ProjectPayment::OPEN_STATUSES);
    }

    private function context(Project $project, ProjectInvoice $invoice, ProjectPayment $payment, int $actor): array
    {
        return [
            'project_id' => $project->id, 'invoice_id' => $invoice->id, 'payment_id' => $payment->id,
            'payment_reference' => $payment->reference, 'actor_id' => $actor,
        ];
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\{Project, ProjectInvoice};
use App\Services\{ProjectCardPayments, ProjectFinance};
use App\Support\ProjectBillingLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProjectPaymentController extends Controller
{
    public function start(Request $request, Project $project, ProjectInvoice $invoice, ProjectCardPayments $payments)
    {
        $this->authorizeInvoice($request, $project, $invoice);
        abort_unless(config('project_payments.stripe.key') && config('project_payments.stripe.secret'), 503);
        $data = $request->validate(['amount' => ProjectBillingController::MONEY, 'reference' => 'required|uuid']);
        try {
            $secret = $payments->start($project, $invoice, strtolower($data['reference']), ProjectFinance::money($data['amount']), $request->user()->id);

            return response()->json(['client_secret' => $secret])->header('Cache-Control', 'no-store');
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->failure('payment_start_failed', $request, $project, $invoice, $exception);

            return response()->json(['message' => 'The card form could not be prepared. Try again.'], 503);
        }
    }

    public function cancel(Request $request, Project $project, ProjectInvoice $invoice, ProjectCardPayments $payments)
    {
        $this->authorizeInvoice($request, $project, $invoice);
        try {
            $payments->cancel($project, $invoice, $request->user()->id);
        } catch (Throwable $exception) {
            $this->failure('payment_cancel_failed', $request, $project, $invoice, $exception);

            return back()->with('error', 'The card attempt could not be cleared. Check its payment status before trying again.');
        }

        return back()->with('status', 'Card attempt cleared.');
    }

    public function verify(Request $request, Project $project, ProjectInvoice $invoice, ProjectCardPayments $payments)
    {
        $this->authorizeInvoice($request, $project, $invoice);
        try {
            $status = $payments->check($project, $invoice, $request->user()->id);
        } catch (Throwable $exception) {
            $this->failure('payment_check_failed', $request, $project, $invoice, $exception);
            $message = 'Payment status is unavailable. Check again shortly.';

            return $request->expectsJson() ? response()->json(['message' => $message], 503) : back()->with('error', $message);
        }
        if ($request->expectsJson()) {
            if ($status === 'completed') {
                $request->session()->flash('status', 'Card payment confirmed.');
            }
            return response()->json(['status' => $status])->header('Cache-Control', 'no-store');
        }

        $message = match ($status) {
            'completed' => 'Card payment confirmed.',
            'pending' => 'This card payment is still pending. Check again shortly.',
            'failed' => 'This payment did not go through. You can resume the card attempt.',
            'cancelled' => 'This card attempt was cleared.',
            default => 'There is no card attempt to check.',
        };
        return back()->with('status', $message);
    }

    private function authorizeInvoice(Request $request, Project $project, ProjectInvoice $invoice): void
    {
        if ($request->routeIs('admin.*')) {
            Gate::authorize('manage', Project::class);
        } else {
            Gate::authorize('view', $project);
            abort_unless($request->user()->id === (int) $project->user_id, 403);
        }
        abort_unless((int) $invoice->project_id === $project->id, 403);
        abort_if(! $request->routeIs('admin.*') && $invoice->status !== 'sent', 404);
    }

    private function failure(string $event, Request $request, Project $project, ProjectInvoice $invoice, Throwable $exception): void
    {
        ProjectBillingLog::record('billing.'.$event, [
            'actor_id' => $request->user()->id, 'route' => $request->route()?->getName(),
            'project_id' => $project->id, 'invoice_id' => $invoice->id,
        ], $exception);
    }
}

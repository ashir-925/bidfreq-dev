<?php

namespace App\Support;

use App\Http\Middleware\RequestTrace;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProjectBillingLog
{
    public static function record(string $action, array $context, ?Throwable $exception = null): void
    {
        $context = array_intersect_key($context, array_flip([
            'project_id', 'invoice_id', 'invoice_reference', 'payment_id', 'payment_reference', 'order_id',
            'actor_id', 'route', 'status', 'previous_status', 'attempt', 'trigger', 'outcome',
        ])) + ['request_id' => request()->attributes->get(RequestTrace::ATTRIBUTE)];
        if ($exception !== null) {
            $context['exception'] = $exception::class;
            $context['exception_origin'] = basename($exception->getFile()).':'.$exception->getLine();
        }
        Log::channel('daily')->log($exception ? 'error' : 'info', $action, $context);
    }
}

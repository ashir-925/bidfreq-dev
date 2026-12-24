<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

class ProjectBillingLog
{
    public static function record(string $action, array $context, ?Throwable $exception = null): void
    {
        Log::channel('daily')->log($exception ? 'error' : 'info', $action, array_intersect_key($context, array_flip([
            'project_id', 'invoice_id', 'invoice_reference', 'payment_id', 'payment_reference', 'order_id',
            'actor_id', 'route', 'status', 'previous_status', 'attempt', 'trigger', 'outcome',
        ])) + ($exception ? ['exception' => $exception::class] : []));
    }
}

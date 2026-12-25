<?php

namespace App\Support;

use App\Http\Middleware\RequestTrace;
use Illuminate\Support\Facades\Log;
use Throwable;

class EstimateLog
{
    public static function record(string $level, string $action, array $context, ?int $started = null, ?Throwable $exception = null): void
    {
        if ($started !== null) {
            $context['duration_ms'] = (int) round((hrtime(true) - $started) / 1_000_000);
        }
        if ($exception !== null) {
            $context['exception'] = $exception::class;
            $context['exception_origin'] = basename($exception->getFile()).':'.$exception->getLine();
            // Keep stack locations and call names. Arguments and exception messages may carry evidence or secrets.
            $context['exception_trace'] = array_map(static fn (array $frame) => [
                'file' => isset($frame['file']) ? basename($frame['file']) : null,
                'line' => $frame['line'] ?? null,
                'call' => ($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? ''),
            ], array_slice($exception->getTrace(), 0, 20));
            if ($exception instanceof \PDOException && preg_match('/^[A-Z0-9]{5}$/D', (string) $exception->getCode())) {
                $context['sqlstate'] = $exception->getCode();
            }
        }
        Log::channel('daily')->log($level, 'BidFreq '.$action, [
            'action' => $action,
            'request_id' => request()->attributes->get(RequestTrace::ATTRIBUTE),
        ] + $context);
    }
}

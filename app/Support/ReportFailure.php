<?php

namespace App\Support;

use App\Http\Middleware\RequestTrace;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

class ReportFailure
{
    public static function log(Throwable $exception, string $action, ?int $userId = null): void
    {
        $request = request();
        // Raw exception text can contain SQL bindings, transport credentials or reset links.
        Log::channel('daily')->error('BidFreq operation failed', [
            'action' => $action,
            'request_id' => $request->attributes->get(RequestTrace::ATTRIBUTE),
            'route' => $request->route()?->getName(),
            'user_id' => $userId ?? (Auth::hasUser() ? Auth::id() : null),
            'exception' => $exception::class,
            'exception_origin' => basename($exception->getFile()).':'.$exception->getLine(),
            'sqlstate' => $exception instanceof PDOException && preg_match('/^[A-Z0-9]{5}$/D', (string) $exception->getCode())
                ? (string) $exception->getCode() : null,
        ]);
    }
}

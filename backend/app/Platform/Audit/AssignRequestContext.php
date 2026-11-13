<?php

declare(strict_types=1);

namespace App\Platform\Audit;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware: gives every request a request id (the caller's X-Request-Id only if it is a UUID, so a
 * client cannot put arbitrary text into the audit log) and records whether it is an API or a web request.
 * Both live in Laravel Context, so queued jobs dispatched by the request carry the request id.
 */
final class AssignRequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $sent = $request->header('X-Request-Id');
        $id = is_string($sent) && Str::isUuid($sent) ? strtolower($sent) : (string) Str::uuid();

        Context::add('request_id', $id);
        Context::addHidden(AuditContext::CHANNEL_KEY, $request->is('api/*') ? 'api' : 'web');

        $response = $next($request);
        if (! $response instanceof Response) {
            throw new LogicException('Expected a response.');
        }

        $response->headers->set('X-Request-Id', $id);

        return $response;
    }

    /** The process outlives the request in tests and long-running servers; nothing may leak into what runs next. */
    public function terminate(Request $request, Response $response): void
    {
        Context::forget('request_id');
        Context::forgetHidden(AuditContext::CHANNEL_KEY);
    }
}

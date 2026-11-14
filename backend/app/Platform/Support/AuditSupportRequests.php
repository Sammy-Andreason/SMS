<?php

declare(strict_types=1);

namespace App\Platform\Support;

use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use Closure;
use Illuminate\Http\Request;

/**
 * Writes one `support.request` audit event (via support) for every request whose only role in the school is
 * Support: a platform owner under a support grant (ARCHITECTURE 2.4, 3.5). The two tenant middlewares run it
 * themselves, once the access is bound, so no school route can skip it: SetSchoolTenant for the web (and for every
 * Livewire update, where it runs as persistent middleware) and ResolveSchool for the API.
 *
 * It writes before the request goes on, so a request that is then refused (a `can:` the support role lacks) or
 * fails is recorded too, and so does a Livewire update, whose persistent pipeline returns at once. `after` holds
 * the method and path of the request really made; for a Livewire update (the update endpoint) it adds the page
 * the component was opened on.
 */
final readonly class AuditSupportRequests
{
    public const string ACTION = 'support.request';

    public function __construct(private AuditWriter $audit) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $this->record($request);

        return $next($request);
    }

    private function record(Request $page): void
    {
        // The same test AuditWriter uses for via = support.
        if (AccessContext::current()?->roles !== [Role::Support]) {
            return;
        }

        // On a Livewire update the middleware sees Livewire's stand-in for the page; the container holds the real one.
        $real = request();

        $after = ['method' => $real->method(), 'path' => $real->path()];
        if ($page->path() !== $real->path()) {
            $after['page'] = $page->path();
        }

        $this->audit->record(self::ACTION, after: $after);
    }
}

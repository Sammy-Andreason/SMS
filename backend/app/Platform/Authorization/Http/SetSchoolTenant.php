<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Http;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Support\AuditSupportRequests;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The `school.web` middleware for the staff web's `/s/{school:slug}/...` routes: the only place web tenancy is
 * applied. Runs after authentication and before route model binding (bootstrap/app.php puts it ahead of
 * SubstituteBindings), so model parameters bind inside the school. On every request, with nothing cached:
 *
 *  1. resolves the slug;
 *  2. sets CurrentSchool (and so the RLS setting), outside any transaction;
 *  3. resolves the user's roles there (SchoolAccess); with no staff role or support (a parent or a student has
 *     neither), or an inactive school, answers 403;
 *  4. binds the AccessContext the permission gates read, and puts the School on the route and the user id into
 *     the log context;
 *  4a. audits the request when its only role is Support (AuditSupportRequests), before anything else can refuse it;
 *  5. clears all of it when the request ends.
 *
 * It is also Livewire persistent middleware (AppServiceProvider), with the route's `can:`: every Livewire update
 * re-runs both against the page's original route. Livewire runs persistent middleware *before* the component
 * hydrates, with a pipeline that returns at once, so nothing here may be undone after $next(): the school stays
 * set for the component's action and is cleared when the request terminates. (Kernel::terminate only calls
 * terminate() on the matched route's middleware, which on an update is Livewire's own route; a terminating
 * callback covers both.) An unknown slug, an inactive school and one the user is not staff in all get the same 403.
 */
final readonly class SetSchoolTenant
{
    public function __construct(
        private Container $container,
        private Application $app,
        private CurrentSchool $current,
        private SchoolAccess $access,
        private AuditSupportRequests $supportRequests,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->container->forgetInstance(AccessContext::class);

        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $school = $this->school($request->route('school'));
        if ($school === null) {
            throw new AccessDeniedHttpException;
        }

        $this->clearWhenTheRequestEnds();
        $this->current->set($school);
        // For logs, and so a job this request dispatches can name who started it (AuditWriter).
        Context::add(ResolveSchool::USER_CONTEXT_KEY, $user->id);

        $access = $this->access->resolve($user, $school);

        // The staff web is for staff and support: a parent's or a student's role here opens nothing.
        if (! $access->isStaff()) {
            $this->clear();

            throw new AccessDeniedHttpException;
        }

        $this->container->instance(AccessContext::class, $access);
        // A route or component that type-hints School gets this one; SubstituteBindings leaves it alone.
        $request->route()?->setParameter('school', $school);

        // A request under support only is audited, whatever happens to it next.
        $response = $this->supportRequests->handle($request, $next);

        return $response instanceof Response ? $response : throw new \LogicException('Expected a response.');
    }

    public function terminate(): void
    {
        $this->clear();
    }

    private function school(mixed $param): ?School
    {
        if ($param instanceof School) {
            return $param;
        }

        return is_string($param) && $param !== '' ? School::query()->where('slug', $param)->first() : null;
    }

    private function clearWhenTheRequestEnds(): void
    {
        // Terminating callbacks are never removed, and a test (or a long-lived worker) terminates the same
        // application more than once: this request's callback clears once.
        $done = false;

        $this->app->terminating(function () use (&$done): void {
            if (! $done) {
                $done = true;
                $this->clear();
            }
        });
    }

    private function clear(): void
    {
        $this->container->forgetInstance(AccessContext::class);
        Context::forget(ResolveSchool::USER_CONTEXT_KEY);

        if ($this->current->get() !== null) {
            $this->current->clear();
        }
    }
}

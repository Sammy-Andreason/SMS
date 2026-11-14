<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Http;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Models\User;
use App\Platform\Support\AuditSupportRequests;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `school` middleware for `/api/v1/schools/{school}/...`, where {school} is the school's uuid. Runs after
 * authentication and before route model binding (bootstrap/app.php puts it ahead of SubstituteBindings), so
 * model parameters bind inside the school. On every request, with nothing cached:
 *
 *  1. sets CurrentSchool to the requested school (outside any transaction);
 *  2. resolves the user's roles there (SchoolAccess); with none, answers 403 school.forbidden;
 *  3. binds the AccessContext the permission gates read, puts the School model on the route and the user id
 *     into the log context, audits a request made as support (AuditSupportRequests), then runs the request;
 *  4. afterwards (and on the 403) forgets the context and puts the previous school back (none, in a request).
 *
 * A malformed id, an unknown school, an inactive one and one the user has no role in all get the same 403
 * school.forbidden body, so the response never tells whether a school exists. (403 rather than 404 because a
 * real but forbidden school must answer 403, and the others must look exactly like it.)
 */
final readonly class ResolveSchool
{
    public const string USER_CONTEXT_KEY = 'user_id';

    public function __construct(
        private Container $container,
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
            throw self::forbidden();
        }

        // A controller that type-hints School gets this one. (School's route key is its slug, for the web routes;
        // left as the uuid string, implicit binding would look the uuid up as a slug and answer 404.)
        $request->route()?->setParameter('school', $school);

        return $this->current->run($school, function (School $school) use ($user, $request, $next): Response {
            // For logs, and so a job this request dispatches can name who started it (AuditWriter).
            Context::add(self::USER_CONTEXT_KEY, $user->id);

            try {
                $access = $this->access->resolve($user, $school);

                if (! $access->hasAnyRole()) {
                    throw self::forbidden();
                }

                $this->container->instance(AccessContext::class, $access);

                // Before anything else can refuse it: a support request is audited even when it is then refused.

                $this->supportRequests->record($request);

                $response = $next($request);

                return $response instanceof Response ? $response : throw new LogicException('Expected a response.');
            } finally {
                $this->container->forgetInstance(AccessContext::class);
                Context::forget(self::USER_CONTEXT_KEY);
            }
        });
    }

    private function school(mixed $param): ?School
    {
        if ($param instanceof School) {
            return $param;
        }

        // Checked before querying: Postgres rejects non-uuid text for a uuid column.
        return is_string($param) && Str::isUuid($param) ? School::query()->find($param) : null;
    }

    private static function forbidden(): Problem
    {
        return new Problem(403, ProblemCodes::SCHOOL_FORBIDDEN);
    }
}

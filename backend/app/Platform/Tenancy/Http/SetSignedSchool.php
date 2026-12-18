<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Http;

use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `school.signed`: the school of a signed link the app opens with no token and no session (plan F2, P10), today only
 * GET /api/v1/files/{tenant}/{file}. It runs after `signed` (bootstrap/app.php puts ValidateSignature ahead of it),
 * so an unsigned or altered link never reaches it, and before route model binding, so the file binds inside the
 * school. The signature is the authority: it was minted (FileStore::appUrl) by an endpoint that checked its own
 * permission. On every request, with nothing cached:
 *
 *  1. reads the route parameter `tenant`, which must be the uuid of an active school, else 404 resource.not_found;
 *  2. sets CurrentSchool (and so the RLS setting) outside any transaction; never a user's access: there is no user,
 *     so no AccessContext is bound and no permission gate can pass;
 *  3. forgets the parameter, so the controller receives only the file;
 *  4. clears the school when the request terminates (as SetSchoolTenant does), after the file has streamed.
 *
 * The parameter is `tenant`, not `school`, on purpose: the school routes' checks want a `can:` this route cannot have.
 * Not a cross-school path (ARCHITECTURE 2.4): it reads one global row, then works inside that one school.
 */
final readonly class SetSignedSchool
{
    public const string PARAMETER = 'tenant';

    public function __construct(
        private Container $container,
        private Application $app,
        private CurrentSchool $current,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->container->forgetInstance(AccessContext::class);

        $route = $request->route();
        $school = $route instanceof Route ? $this->school($route->parameter(self::PARAMETER)) : null;
        if ($route === null || $school === null) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        $this->clearWhenTheRequestEnds();
        $this->current->set($school);
        $route->forgetParameter(self::PARAMETER);

        $response = $next($request);

        return $response instanceof Response ? $response : throw new LogicException('Expected a response.');
    }

    private function school(mixed $param): ?School
    {
        // Checked before querying: Postgres rejects non-uuid text for a uuid column.
        return is_string($param) && Str::isUuid($param) ? School::query()->active()->find($param) : null;
    }

    private function clearWhenTheRequestEnds(): void
    {
        // Terminating callbacks are never removed, and a test (or a long-lived worker) terminates the same
        // application more than once: this request's callback clears once.
        $done = false;

        $this->app->terminating(function () use (&$done): void {
            if (! $done) {
                $done = true;
                $this->container->forgetInstance(AccessContext::class);

                if ($this->current->get() !== null) {
                    $this->current->clear();
                }
            }
        });
    }
}

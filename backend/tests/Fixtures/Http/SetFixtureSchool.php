<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Test-only stand-in for Task 8's `school` middleware: runs the request as the school named by the
 * `{school}` uuid, with no membership check, and clears it afterwards.
 */
final class SetFixtureSchool
{
    public function handle(Request $request, Closure $next): Response
    {
        $param = $request->route('school');
        $school = $param instanceof School ? $param : School::query()->find(is_string($param) ? $param : null);

        if ($school === null) {
            throw new NotFoundHttpException;
        }

        return app(CurrentSchool::class)->run($school, function () use ($next, $request): Response {
            $response = $next($request);

            return $response instanceof Response ? $response : throw new \LogicException('Expected a response.');
        });
    }
}

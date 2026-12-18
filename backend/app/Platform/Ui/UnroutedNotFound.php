<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\Http\SetSchoolTenant;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The staff web's 404 for a URL no route answers (Stage 2 recheck N3). Such a request never ran the web group, so the
 * page could not tell a signed-in user from a guest and offered "Sign in" to both. This starts the session the way the
 * group does, and under `/s/{slug}/...` sets the school the way the staff web does, so ErrorPage names it for someone
 * who is staff in it. Anyone else (another school's slug, one that does not exist, a guest) gets the same plain 404,
 * which says nothing of whether the school exists.
 */
final readonly class UnroutedNotFound
{
    public function __construct(private Container $container) {}

    public function render(Request $request): Response
    {
        $response = (new Pipeline($this->container))->send($request)
            ->through([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class])
            ->then(fn (Request $started): Response => $this->page($started));

        return $response instanceof Response ? $response : throw new \LogicException('Expected a response.');
    }

    private function page(Request $request): Response
    {
        $segments = $request->segments();

        if (count($segments) >= 2 && $segments[0] === 's' && $request->user() !== null) {
            $route = new Route('GET', 's/{school}/{path?}', []);
            $route->bind($request);
            $request->setRouteResolver(fn (): Route => $route);

            try {
                $this->container->make(SetSchoolTenant::class)->handle($request, fn (): Response => response('', 404));
            } catch (AccessDeniedHttpException|AuthenticationException) {
                // Not staff in that school, or no such school: the page below, with no school named.
            }
        }

        return response()->view('errors.404', [], 404);
    }
}

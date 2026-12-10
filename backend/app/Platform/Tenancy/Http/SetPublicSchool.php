<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Http;

use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\PublicAddress;
use App\Platform\Tenancy\PublicHosts;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\URL;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `school.public`: the school of a public website request (website plan W2, N3), for anonymous visitors. The only
 * place a public request gets a school. Runs inside the `web` group, before route model binding (bootstrap/app.php
 * puts it ahead of SubstituteBindings) and before `module:website`. On every request, with nothing cached:
 *
 *  1. finds the school: from the route parameter `site` (an active school's slug, under /site/{site}) or else
 *     `websiteHost` (an active school's website_domain, PublicHosts::schoolFor); with neither, or no such active
 *     school, answers 404 (the site's refusal page, rendered by the module that owns the site);
 *  2. sets CurrentSchool (and so the RLS setting) outside any transaction, and binds the PublicAddress it came by;
 *     never a user's access: whoever is signed in, a visitor here has no AccessContext;
 *  3. fills the URL default of that parameter and forgets the parameter on the route. Laravel hands route parameters
 *     to a controller by position (ControllerDispatcher::resolveParameters), so without this a page's `show($slug)`
 *     would receive the host;
 *  4. clears all of it when the request terminates (as SetSchoolTenant does), the URL defaults included.
 *
 * An unknown host, an unknown slug and an inactive school answer the same 404; a school with the website off gets the
 * same one from `module:website`.
 */
final readonly class SetPublicSchool
{
    /** The route parameters of the two addresses: the slug under /site/{site}, and the school's own domain. */
    public const string SLUG_PARAMETER = 'site';

    public const string HOST_PARAMETER = 'websiteHost';

    public function __construct(
        private Container $container,
        private Application $app,
        private CurrentSchool $current,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->container->forgetInstance(AccessContext::class);
        $this->clearAddress();

        $route = $request->route();
        if (! $route instanceof Route) {
            throw new NotFoundHttpException;
        }

        [$school, $address] = $this->resolve($route);
        if ($school === null || $address === null) {
            throw new NotFoundHttpException;
        }

        $this->clearWhenTheRequestEnds();
        $this->current->set($school);
        $this->container->instance(PublicAddress::class, $address);

        $parameter = $address->mode === PublicAddress::SLUG ? self::SLUG_PARAMETER : self::HOST_PARAMETER;
        URL::defaults([$parameter => $address->value]);
        $route->forgetParameter(self::SLUG_PARAMETER);
        $route->forgetParameter(self::HOST_PARAMETER);

        $response = $next($request);

        return $response instanceof Response ? $response : throw new LogicException('Expected a response.');
    }

    /** @return array{0: School|null, 1: PublicAddress|null} */
    private function resolve(Route $route): array
    {
        $slug = $route->parameter(self::SLUG_PARAMETER);
        if (is_string($slug) && $slug !== '') {
            return [School::query()->active()->where('slug', $slug)->first(), new PublicAddress(PublicAddress::SLUG, $slug)];
        }

        $host = $route->parameter(self::HOST_PARAMETER);
        if (is_string($host) && $host !== '') {
            return [PublicHosts::schoolFor($host), new PublicAddress(PublicAddress::HOST, $host)];
        }

        return [null, null];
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
        $this->clearAddress();

        if ($this->current->get() !== null) {
            $this->current->clear();
        }
    }

    /** Forgets the address and its URL defaults (the generator reads a null default as none). */
    private function clearAddress(): void
    {
        $this->container->forgetInstance(PublicAddress::class);
        URL::defaults([self::SLUG_PARAMETER => null, self::HOST_PARAMETER => null]);
    }
}

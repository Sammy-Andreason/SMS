<?php

declare(strict_types=1);

namespace App\Modules\Website;

use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsiteMessage;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePerson;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\Site\SiteContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\PublicAddress;
use App\Platform\Tenancy\PublicHosts;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WebsiteServiceProvider extends ServiceProvider
{
    /**
     * The refusals a visitor of a public site can meet, with the line the `refused` page shows for each (plan N27):
     * a page or school not found (an unknown host or slug, an inactive school, the website off), an expired form
     * (CSRF), too many tries (the forms' throttle) and a too large upload.
     */
    public const array REFUSALS = [
        404 => 'website.public.refused.not_found',
        // A method no site page takes (a POST to a page): the site's pages answer GET only. Sent as a 404 (refused()).
        405 => 'website.public.refused.not_found',
        419 => 'website.public.refused.expired',
        429 => 'website.public.refused.too_many',
        413 => 'website.public.refused.too_large',
    ];

    /** The public forms' allowance per IP (W11, N25); a refused form counts as a try. */
    public const int FORMS_PER_MINUTE = 3;

    public const int FORMS_PER_DAY = 20;

    public function register(): void
    {
        // A public page's context, built from what SetPublicSchool resolved (not shared: one per request).
        $this->app->bind(SiteContext::class, fn (Application $app): SiteContext => SiteContext::forPublicRequest(
            $app->make(CurrentSchool::class),
            $app->make(PublicAddress::class),
        ));
    }

    public function boot(): void
    {
        // The Website views (`website::livewire.*` staff screens, `website::public.*` public pages), the public pages'
        // anonymous components (`<x-site::photo>`), and Livewire's name for this module's screens.
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'website');
        Blade::anonymousComponentPath(__DIR__.'/Resources/views/components', 'site');
        Livewire::addNamespace('website', classNamespace: 'App\\Modules\\Website\\Livewire');

        // Stable audit subject names (merged into the map; never class names). Later tasks add theirs.
        Relation::morphMap([
            'website.album' => WebsiteAlbum::class,
            'website.event' => WebsiteEvent::class,
            'website.message' => WebsiteMessage::class,
            'website.page' => WebsitePage::class,
            'website.people_group' => WebsitePeopleGroup::class,
            'website.person' => WebsitePerson::class,
            'website.photo' => WebsitePhoto::class,
            'website.post' => WebsitePost::class,
        ]);

        // The public forms' throttle (W11, N25): by the visitor's IP alone, so the school's domain and /site/{slug} share
        // one allowance. It runs before SetPublicSchool (ThrottleRequests sorts before SubstituteBindings), so it needs
        // no school. The two limits have keys of their own: one key would share one counter between them.
        RateLimiter::for('website.forms', fn (Request $request): array => [
            Limit::perMinute(self::FORMS_PER_MINUTE)->by('minute|'.$request->ip()),
            Limit::perDay(self::FORMS_PER_DAY)->by('day|'.$request->ip()),
        ]);

        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->renderable(fn (HttpException $e, Request $request): ?Response => self::refused($e, $request));
            }
        });
    }

    /**
     * A refusal on a public site (PublicHosts::isSiteRequest: a school's domain, or under /site/ on a staff host), in
     * the site's design with the same status, whether or not a route matched or SetPublicSchool ran (429 comes from
     * the throttle before it, 413 before routing). It reads no school content, so the four 404s (unknown host,
     * unknown slug, inactive school, website off) are one page. A 405 is answered as that 404, status 404 and no
     * Allow header (followups M7): cached routes refuse a path with a `.` segment as a 405 where uncached ones give a
     * 404, and a site has no other verb worth offering. The rest is left to the framework, and so is an API or JSON
     * request (its problem response).
     */
    private static function refused(HttpException $e, Request $request): ?Response
    {
        $line = self::REFUSALS[$e->getStatusCode()] ?? null;

        if ($line === null || ! PublicHosts::isSiteRequest($request) || $request->is('api/*') || $request->expectsJson()) {
            return null;
        }

        [$status, $headers] = $e->getStatusCode() === 405 ? [404, []] : [$e->getStatusCode(), $e->getHeaders()];

        return response()->view('website::public.refused', ['line' => $line, 'home' => self::homeOf($request)], $status, $headers);
    }

    /**
     * The site's home as the request names it: `/site/{slug}` under /site/ on a staff host (the slug as asked, only
     * when it is shaped as one, since it is request input), else `/`.
     */
    private static function homeOf(Request $request): string
    {
        $slug = $request->segment(2);

        return PublicHosts::isStaffHost($request->getHost()) && is_string($slug) && preg_match('/^[a-z0-9-]+$/', $slug) === 1
            ? '/site/'.$slug
            : '/';
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Website\Site;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\Photos\PhotoUrls;
use Illuminate\Routing\Route as MatchedRoute;
use Illuminate\Support\Facades\Route;

/**
 * Links between a school's public pages, for the mode the page is in (SiteContext). Every public route has two names,
 * `site.host.{name}` (the school's domain) and `site.slug.{name}` (/site/{slug}):
 *
 *  - host: root paths (`/`, `/news`), the host filled by the URL default SetPublicSchool set; an absolute address
 *    (canonical, sitemap, robots.txt's sitemap line, og:url) is on the school's stored domain over https, never the
 *    host or scheme the visitor used (`www.`, plain http behind a proxy; WR102);
 *  - slug: `/site/{slug}/...` paths, the slug filled the same way;
 *  - preview: SetPublicSchool has not run and there are no URL defaults, so the host or the slug is passed here, and a
 *    link goes to the public address of the same page: on the school's domain if it has one, else /site/{slug}.
 */
final readonly class SiteUrls
{
    public function __construct(private SiteContext $site) {}

    /** Whether the site has a page named $name (later tasks add theirs; the nav shows only pages that exist). */
    public static function has(string $name): bool
    {
        return Route::has('site.host.'.$name);
    }

    /**
     * What a root-relative link (`/gallery`) is prefixed with: empty on the host, `/site/{slug}` in slug mode, the
     * public address of the site's home in preview.
     */
    public function base(): string
    {
        return rtrim($this->to('home'), '/');
    }

    /** @param  array<string, mixed>  $parameters */
    public function to(string $name, array $parameters = []): string
    {
        return $this->url($name, $parameters, false);
    }

    /**
     * The address of a button's target (a key of PageSchema::TARGETS, W9) for this page's mode: built from the fixed
     * path only, never from typed text. Null for none (blank, or a key the list does not have).
     */
    public function target(string $target): ?string
    {
        $path = PageSchema::TARGETS[$target] ?? null;

        return match ($path) {
            null => null,
            '/' => $this->to('home'),
            default => $this->base().$path,
        };
    }

    /** @param  array<string, mixed>  $parameters */
    public function absolute(string $name, array $parameters = []): string
    {
        return $this->url($name, $parameters, true);
    }

    /**
     * The page's canonical address (W12, N30): on the school's own domain only, the absolute address of the route the
     * request reached, with its slug but no query (a news list's kind and page are views of /news). Null in slug mode
     * and the preview (those pages carry noindex instead), and for the not-found catch-all.
     */
    public function canonical(): ?string
    {
        $route = request()->route();
        $name = $route instanceof MatchedRoute ? $route->getName() : null;
        if ($this->site->mode !== SiteContext::HOST || $name === null || ! str_starts_with($name, 'site.host.') || $name === 'site.host.missing') {
            return null;
        }

        $parameters = [];
        foreach ($route->parameters() as $key => $value) {
            if (is_string($key) && $key !== 'websiteHost') {
                $parameters[$key] = $value;
            }
        }

        return $this->absolute(substr($name, strlen('site.host.')), $parameters);
    }

    /**
     * The address of $photo at $width (one of PublicImages::WIDTHS) for this page: its public copy on the site (null
     * until written, and for no photo: the slot is left out), a signed link to its private original in the preview.
     */
    public function photo(?WebsitePhoto $photo, int $width): ?string
    {
        if ($photo === null) {
            return null;
        }
        $urls = app(PhotoUrls::class);

        return $this->site->preview ? $urls->preview($photo) : $urls->public($photo, $width);
    }

    /** @param  array<string, mixed>  $parameters */
    private function url(string $name, array $parameters, bool $absolute): string
    {
        $school = $this->site->school;

        return match ($this->site->mode) {
            SiteContext::HOST => $absolute && $school->website_domain !== null
                ? self::onDomain('https', $school->website_domain, $name, $parameters)
                : route('site.host.'.$name, $parameters, $absolute),
            SiteContext::SLUG => route('site.slug.'.$name, $parameters, $absolute),
            // The school's domain is another host than the staff one the preview is on, so its links are absolute, in
            // the preview's scheme and on the default port (never the staff address's port).
            default => $school->website_domain !== null
                ? self::onDomain(request()->getScheme(), $school->website_domain, $name, $parameters)
                : route('site.slug.'.$name, ['site' => $school->slug, ...$parameters], $absolute),
        };
    }

    /**
     * The address of the host-mode page $name on $domain in $scheme, on the default port, with no trailing slash.
     *
     * @param  array<string, mixed>  $parameters
     */
    private static function onDomain(string $scheme, string $domain, string $name, array $parameters): string
    {
        return $scheme.'://'.$domain.rtrim(route('site.host.'.$name, ['websiteHost' => $domain, ...$parameters], false), '/');
    }
}

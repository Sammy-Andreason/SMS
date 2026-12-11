<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use Illuminate\Http\Response;

/**
 * `/robots.txt` on the school's own domain (website plan W12, N30): every page may be indexed, and the sitemap is
 * named. Under /site/{slug} on a staff host it is the site's not-found page (the staff host's own robots.txt, a
 * Platform route, keeps search engines out of the whole host).
 */
final readonly class Robots
{
    public function __invoke(SiteContext $site): Response
    {
        if ($site->mode !== SiteContext::HOST) {
            return NotFound::page($site);
        }

        $sitemap = (new SiteUrls($site))->absolute('sitemap');

        return response("User-agent: *\nAllow: /\n\nSitemap: {$sitemap}\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}

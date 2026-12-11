<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\PageKey;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Response;

/**
 * `/sitemap.xml` on the school's own domain (website plan W12, N30): the absolute address of each page of the site
 * (the nine page texts' eight addresses: the `site` text has none of its own), then every published post and every
 * published event, each with `lastmod` where it has a date (a page's last publish, an item's last change). Under
 * /site/{slug} on a staff host it is the site's not-found page: those addresses are not the ones to index.
 */
final readonly class Sitemap
{
    public function __invoke(SiteContext $site, PublicSite $reads): Response
    {
        if ($site->mode !== SiteContext::HOST) {
            return NotFound::page($site);
        }

        $urls = new SiteUrls($site);
        $published = $reads->pagesPublishedAt();
        $entries = [];
        foreach (PageKey::cases() as $page) {
            if ($page !== PageKey::Site) {
                $entries[] = [$urls->absolute($page->routeName()), $published[$page->value] ?? null];
            }
        }
        $items = $reads->sitemapItems();
        foreach ($items['posts'] as $post) {
            $entries[] = [$urls->absolute('news.show', ['slug' => $post->slug]), $post->updated_at];
        }
        foreach ($items['events'] as $event) {
            $entries[] = [$urls->absolute('events.show', ['slug' => $event->slug]), $event->updated_at];
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($entries as [$loc, $lastmod]) {
            $xml .= '  <url><loc>'.self::escape($loc).'</loc>'.($lastmod instanceof DateTimeInterface ? '<lastmod>'.CarbonImmutable::instance($lastmod)->utc()->toAtomString().'</lastmod>' : '')."</url>\n";
        }

        return response($xml."</urlset>\n", 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

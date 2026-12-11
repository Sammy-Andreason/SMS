<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\PageKey;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Site\SiteContext;
use Illuminate\Http\Response;

/**
 * Events on the public site (website plan W7, N17): the calendar page (`/events`: the calendar shell main.js fills, the
 * upcoming events as a list that stands alone with JavaScript off, and the past events with their write-ups and
 * photos) and one event's page (`/events/{slug}`, in the article markup, with its Open Graph tags). Published events
 * only, through PublicSite; a draft's or an unknown slug is the site's not-found page.
 */
final readonly class EventPages
{
    public function index(SiteContext $site, PublicSite $reads): Response
    {
        return SitePages::render('website::public.events', $site, [
            'upcoming' => $reads->upcomingEvents(),
            'past' => $reads->pastEvents(),
            'text' => $reads->page(PageKey::Events),
        ]);
    }

    public function show(SiteContext $site, PublicSite $reads, string $slug): Response
    {
        $event = $reads->event($slug);

        return $event === null ? NotFound::page($site) : self::page($site, $event);
    }

    /** One event's page, as the public site and the staff preview show it ($event's photos loaded, cover first). */
    public static function page(SiteContext $site, WebsiteEvent $event): Response
    {
        return SitePages::render('website::public.event', $site, ['event' => $event, 'heroPhoto' => SitePages::heroPhoto()]);
    }
}

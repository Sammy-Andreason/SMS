<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\PageKey;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use Illuminate\Http\Response;

/**
 * The school's public pages (website plan W2 on). Each reads only through Queries\PublicSite (an architecture rule
 * pins it) and renders a view under `website::public`. A draft or an unknown slug renders NotFound::page(), never a
 * bare 404. Home and Contact (W9), About, Academics and Admissions (W10) are rendered
 * from their published page text.
 */
final readonly class SitePages
{
    public function home(SiteContext $site, PublicSite $reads): Response
    {
        return self::render('website::public.home', $site, self::homeData($reads, $reads->page(PageKey::Home)));
    }

    public function about(SiteContext $site, PublicSite $reads): Response
    {
        return self::render('website::public.about', $site, ['about' => $reads->page(PageKey::About), 'groups' => $reads->peopleGroups()]);
    }

    public function academics(SiteContext $site, PublicSite $reads): Response
    {
        return self::render('website::public.academics', $site, ['academics' => $reads->page(PageKey::Academics)]);
    }

    public function admissions(SiteContext $site, PublicSite $reads): Response
    {
        return self::render('website::public.admissions', $site, ['admissions' => $reads->page(PageKey::Admissions)]);
    }

    public function contact(SiteContext $site, PublicSite $reads): Response
    {
        return self::render('website::public.contact', $site, ['contact' => $reads->page(PageKey::Contact)]);
    }

    /**
     * The home page's view data: its text $home (the published one, or the draft in the staff preview), the next three
     * events, the latest three posts and the gallery's first three covers.
     *
     * @return array<string, mixed>
     */
    public static function homeData(PublicSite $reads, mixed $home): array
    {
        return [
            'home' => $home,
            'upcoming' => $reads->upcomingEvents(3),
            'posts' => $reads->latestPosts(3),
            'covers' => $reads->albumCovers(3),
        ];
    }

    /**
     * $view with the context and its links, as every public page (and the staff preview of one) renders, with the
     * site's own text (the `site` page: logo, footer, contact details) the layout shows; $data's `siteText` replaces
     * it (the staff preview of a draft).
     *
     * @param  array<string, mixed>  $data
     */
    public static function render(string $view, SiteContext $site, array $data = [], int $status = 200): Response
    {
        return response()->view($view, [
            'site' => $site,
            'urls' => new SiteUrls($site),
            'siteText' => $data['siteText'] ?? app(PublicSite::class)->page(PageKey::Site),
            ...$data,
        ], $status);
    }

    /** The home page's hero photo, published: the link preview's photo for a page with none of its own (W6, W7). */
    public static function heroPhoto(): ?WebsitePhoto
    {
        return app(PublicSite::class)->page(PageKey::Home)->photo('hero.photo');
    }
}

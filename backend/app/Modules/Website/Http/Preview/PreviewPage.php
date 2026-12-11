<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Preview;

use App\Modules\Website\Http\Public\SitePages;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKey;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Site\SiteContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Response;

/**
 * `/website/preview/pages/{page}`: one page as the site would show it with its draft (website plan W9), for holders
 * of website.manage only: the preview ribbon, noindex, the striped placeholder where a photo box is empty. The page is
 * looked up in the current school only (RLS), so another school's id is not found. The `site` page's draft shows in
 * the home page's header and footer. About shows Our People as the site does (people have no draft).
 */
final readonly class PreviewPage
{
    public function __invoke(CurrentSchool $current, School $school, WebsitePage $page, PublicSite $reads): Response
    {
        $site = SiteContext::forPreview($current);
        $text = PreviewTexts::of($page->key, $page);

        return match ($page->key) {
            PageKey::Home => SitePages::render('website::public.home', $site, SitePages::homeData($reads, $text)),
            PageKey::Site => SitePages::render('website::public.home', $site, [...SitePages::homeData($reads, PreviewTexts::of(PageKey::Home)), 'siteText' => $text]),
            PageKey::Contact => SitePages::render('website::public.contact', $site, ['contact' => $text]),
            PageKey::Events => SitePages::render('website::public.events', $site, ['upcoming' => $reads->upcomingEvents(), 'past' => $reads->pastEvents(), 'text' => $text]),
            PageKey::News => SitePages::render('website::public.news', $site, ['posts' => $reads->posts(null, 1), 'kind' => null, 'text' => $text]),
            PageKey::Gallery => SitePages::render('website::public.gallery', $site, ['albums' => $reads->albums(), 'text' => $text]),
            PageKey::About => SitePages::render('website::public.about', $site, ['about' => $text, 'groups' => $reads->peopleGroups()]),
            PageKey::Academics => SitePages::render('website::public.academics', $site, ['academics' => $text]),
            PageKey::Admissions => SitePages::render('website::public.admissions', $site, ['admissions' => $text]),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PageKey;
use App\Modules\Website\PostKind;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Site\SiteContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * News & Updates on the public site (website plan W6, N19): the list (`/news`, `?kind=` one of PostKind else every
 * kind, `?page=`, 10 a page, the tabs and the pager as links so it works with JavaScript off) and one article
 * (`/news/{slug}`). Published posts only, through PublicSite; a draft's or an unknown slug, and a page past the last,
 * is the site's not-found page.
 */
final readonly class NewsPages
{
    public function index(Request $request, SiteContext $site, PublicSite $reads): Response
    {
        $kind = $request->query('kind');
        $kind = is_string($kind) ? PostKind::tryFrom($kind) : null;
        $page = $request->query('page');
        $page = is_string($page) && ctype_digit($page) && strlen($page) <= 6 ? max(1, (int) $page) : 1;

        $posts = $reads->posts($kind, $page);
        if ($page > 1 && $posts->isEmpty()) {
            return NotFound::page($site);
        }

        return SitePages::render('website::public.news', $site, ['posts' => $posts, 'kind' => $kind, 'text' => $reads->page(PageKey::News)]);
    }

    public function show(SiteContext $site, PublicSite $reads, string $slug): Response
    {
        $post = $reads->post($slug);

        return $post === null ? NotFound::page($site) : self::article($site, $post);
    }

    /** One post's article page, as the public site and the staff preview show it. */
    public static function article(SiteContext $site, WebsitePost $post): Response
    {
        return SitePages::render('website::public.article', $site, ['post' => $post, 'heroPhoto' => SitePages::heroPhoto()]);
    }
}

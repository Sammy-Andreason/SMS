<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use Illuminate\Http\Response;

/**
 * The school's public pages (website plan W2 on). Each reads only through Queries\PublicSite (an architecture rule
 * pins it) and renders a view under `website::public`. A draft or an unknown slug renders NotFound::page(), never a
 * bare 404. The home page is a placeholder (the page head with the school's name) until W9.
 */
final readonly class SitePages
{
    public function home(SiteContext $site): Response
    {
        return self::render('website::public.home', $site);
    }

    /**
     * $view with the context and its links, as every public page (and the staff preview of one) renders.
     *
     * @param  array<string, mixed>  $data
     */
    public static function render(string $view, SiteContext $site, array $data = [], int $status = 200): Response
    {
        return response()->view($view, ['site' => $site, 'urls' => new SiteUrls($site), ...$data], $status);
    }
}

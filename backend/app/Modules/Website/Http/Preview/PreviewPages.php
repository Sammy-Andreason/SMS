<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Preview;

use App\Modules\Website\Http\Public\SitePages;
use App\Modules\Website\PageKey;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Site\SiteContext;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\Response;

/**
 * The staff preview of the school's site (website plan W2, W9): `/website/preview`, the home page with the drafts of
 * its text and of the site's own (header and footer), with SiteContext::preview set (the "Preview" ribbon, noindex,
 * the striped placeholders where a photo is missing). Its links go to the public address of each page. One page's
 * preview is PreviewPage.
 */
final readonly class PreviewPages
{
    public function home(CurrentSchool $current, PublicSite $reads): Response
    {
        return SitePages::render('website::public.home', SiteContext::forPreview($current), [
            ...SitePages::homeData($reads, PreviewTexts::of(PageKey::Home)),
            'siteText' => PreviewTexts::of(PageKey::Site),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Preview;

use App\Modules\Website\Http\Public\SitePages;
use App\Modules\Website\Site\SiteContext;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\Response;

/**
 * The staff preview of the school's public pages (website plan W2): staff routes under /s/{school}/website/preview,
 * behind website.manage and module:website, each rendering the public view with SiteContext::preview set (the
 * "Preview" ribbon, noindex, the striped placeholders where a photo is missing, and, from the content tasks on, the
 * drafts). Its links go to the public address of each page. Each content task adds its page here.
 */
final readonly class PreviewPages
{
    public function home(CurrentSchool $current): Response
    {
        return SitePages::render('website::public.home', SiteContext::forPreview($current));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\PageKey;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Site\SiteContext;
use Illuminate\Http\Response;

/**
 * The gallery on the public site (website plan W8): every album with a public photo, in the gallery's order, as the
 * demo's album sections, each photo a link to its large copy that main.js opens in the lightbox (with JavaScript off
 * the link opens the photo itself). Read only through PublicSite.
 */
final readonly class GalleryPage
{
    public function __invoke(SiteContext $site, PublicSite $reads): Response
    {
        return SitePages::render('website::public.gallery', $site, ['albums' => $reads->albums(), 'text' => $reads->page(PageKey::Gallery)]);
    }
}

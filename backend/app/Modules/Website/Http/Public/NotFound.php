<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Public;

use App\Modules\Website\Site\SiteContext;
use Illuminate\Http\Response;

/**
 * The site's not-found page, in the site's design with the school's name, answered with 404: the last public route
 * (`missing`, any path no page took) and every page that finds no published item by its slug. A refusal before the
 * school is known (an unknown host or slug, the website off) is the standalone `refused` page instead
 * (WebsiteServiceProvider).
 */
final readonly class NotFound
{
    public function __invoke(SiteContext $site): Response
    {
        return self::page($site);
    }

    public static function page(SiteContext $site): Response
    {
        return SitePages::render('website::public.not-found', $site, ['notFound' => true], 404);
    }
}

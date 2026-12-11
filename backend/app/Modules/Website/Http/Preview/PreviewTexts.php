<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Preview;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\PageContent;
use App\Modules\Website\Pages\PageSchema;

/**
 * A page's text as the staff preview shows it (website plan W9): the draft when there is one, else the published
 * text, with every photo it holds (shown through short-lived private links). Staff side only: the public site reads
 * published text through Queries\PublicSite.
 */
final class PreviewTexts
{
    /** The text of $page, or of the current school's page $key (empty when it has no row). */
    public static function of(PageKey $key, ?WebsitePage $page = null): PageContent
    {
        $page ??= WebsitePage::query()->where('key', $key)->first();
        $content = array_replace_recursive(PageSchema::blank($key), $page?->editing() ?? []);
        $ids = array_values(PageSchema::photoIds($key, $content));

        return PageContent::of($content, $ids === [] ? [] : WebsitePhoto::query()->whereKey($ids)->get());
    }
}

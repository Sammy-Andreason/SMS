<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Preview;

use App\Modules\Website\Http\Public\NewsPages;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\Site\SiteContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Response;

/**
 * `/website/preview/posts/{post}`: one post's article as the site would show it, a draft included (website plan W6),
 * for holders of website.manage only: the preview ribbon, noindex, the cover through a short-lived private link. The
 * post is looked up in the current school only (RLS), so another school's id is not found.
 */
final readonly class PreviewPost
{
    public function __invoke(CurrentSchool $current, School $school, WebsitePost $post): Response
    {
        return NewsPages::article(SiteContext::forPreview($current), $post->loadMissing('cover'));
    }
}

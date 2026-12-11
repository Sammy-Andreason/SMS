<?php

declare(strict_types=1);

namespace App\Modules\Website\Http\Preview;

use App\Modules\Website\Http\Public\EventPages;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Queries\PublicSite;
use App\Modules\Website\Site\SiteContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Response;

/**
 * `/website/preview/events/{event}`: one event's page as the site would show it, a draft included (website plan W7),
 * for holders of website.manage only: the preview ribbon, noindex, every one of its photos through short-lived private
 * links. The event is looked up in the current school only (RLS), so another school's id is not found.
 */
final readonly class PreviewEvent
{
    public function __invoke(CurrentSchool $current, School $school, WebsiteEvent $event): Response
    {
        $event->load(['photos' => fn (HasMany $query) => PublicSite::publicPhotos($query, onlyPublic: false)]);

        return EventPages::page(SiteContext::forPreview($current), $event);
    }
}

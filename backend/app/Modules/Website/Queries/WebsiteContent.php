<?php

declare(strict_types=1);

namespace App\Modules\Website\Queries;

use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePerson;
use App\Modules\Website\Models\WebsitePost;

/**
 * What the school's website holds, for the staff side (website plan W9).
 */
final readonly class WebsiteContent
{
    /**
     * Whether the school has no website content: no page ever published, and no post, event, album or person of Our
     * People (a group alone is not content). The one definition of it everywhere (W12's starting content, its
     * start-page offer and SwitchWebsiteOn). The empty page rows EnsurePages makes, and a saved draft, are no content.
     */
    public function isEmpty(): bool
    {
        return ! WebsitePage::query()->whereNotNull('published_at')->exists()
            && ! WebsitePost::query()->exists()
            && ! WebsiteEvent::query()->exists()
            && ! WebsiteAlbum::query()->exists()
            && ! WebsitePerson::query()->exists();
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Photos\PublicPhotos;
use App\Modules\Website\PublishStatus;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Takes an event off the site: it is a draft again (audited as `website.event.unpublished`), its page answers the
 * site's not-found page, and every one of its photos is withdrawn (their public copies deleted after commit). A draft
 * is left as it is. Needs website.manage.
 */
final readonly class UnpublishEvent
{
    public function __construct(private CurrentSchool $current, private PublicPhotos $publicPhotos) {}

    public function handle(WebsiteEvent $event): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        if (! $event->isPublished()) {
            return;
        }

        Transactions::run(function () use ($event): void {
            $event->status = PublishStatus::Draft;
            $event->published_at = null;
            $event->save();

            foreach ($event->photos()->get() as $photo) {
                $this->publicPhotos->withdraw($photo);
            }
        });
    }
}

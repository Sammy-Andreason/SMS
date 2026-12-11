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
 * Publishes an event: visitors see it at once (audited as `website.event.published`), and every one of its photos gets
 * its public copies (written after commit). Already published, nothing changes. Needs website.manage.
 */
final readonly class PublishEvent
{
    public function __construct(private CurrentSchool $current, private PublicPhotos $publicPhotos) {}

    public function handle(WebsiteEvent $event): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        if ($event->isPublished()) {
            return;
        }

        Transactions::run(function () use ($event): void {
            $event->status = PublishStatus::Published;
            $event->published_at = now()->toImmutable();
            $event->save();

            foreach ($event->photos()->get() as $photo) {
                $this->publicPhotos->publish($photo);
            }
        });
    }
}

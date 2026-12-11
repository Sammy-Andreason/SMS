<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Deletes an event, published or not (the screen asks to confirm first; the website's delete exception, ARCHITECTURE
 * 3.4, plan N6), audited as `website.event.deleted`, with every one of its photos (DeletePhoto: withdrawn, every public
 * width deleted after commit, the row deleted, the stored original kept). One transaction: a refused photo keeps the
 * event too. Needs website.manage.
 */
final readonly class DeleteEvent
{
    public function __construct(private CurrentSchool $current, private DeletePhoto $deletePhoto) {}

    public function handle(WebsiteEvent $event): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($event): void {
            // The event's row locked first, as UploadPhotos locks it: a photo being added waits, or is added before
            // these are read, never between (its foreign key would then refuse the delete).
            WebsiteEvent::query()->lockForUpdate()->findOrFail($event->id);
            // The photos first: their foreign key to the event would refuse its delete.
            foreach ($event->photos()->get() as $photo) {
                $this->deletePhoto->handle($photo);
            }
            $event->delete();
        });
    }
}

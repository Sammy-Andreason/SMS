<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\Photos\PublicPhotos;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Publishes a page's draft (website plan W9): visitors see it at once, the draft is gone, published_at is now. Every
 * photo the new text shows gets its public copies (PublicPhotos::publish, written after commit; nothing changes for
 * one whose copies are written, and one whose write failed is queued again). A photo the old text showed and the new
 * one does not is withdrawn and its row deleted (DeletePhoto: its copies are removed after commit; its stored
 * original stays, N6): so a photo replaced in a draft keeps its copies until the draft is published (Review Focus 5).
 * With no draft as stored, only the published photos' copies are seen to. Decided from the page's row under its
 * lock. Needs website.manage.
 */
final readonly class PublishPage
{
    public function __construct(private CurrentSchool $current, private PublicPhotos $publicPhotos, private DeletePhoto $deletePhoto) {}

    public function handle(WebsitePage $page): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($page): void {
            $page->lockAsStored();
            $old = array_values(PageSchema::photoIds($page->key, $page->published));

            if ($page->draft !== null) {
                $page->published = $page->draft;
                $page->draft = null;
                $page->published_at = now()->toImmutable();
                $page->save();
            }

            $shown = array_values(array_unique(PageSchema::photoIds($page->key, $page->published)));
            foreach (WebsitePhoto::query()->whereKey($shown)->lockForUpdate()->get() as $photo) {
                $this->publicPhotos->publish($photo);
            }
            foreach (WebsitePhoto::query()->whereKey(array_values(array_diff($old, $shown)))->get() as $photo) {
                $this->deletePhoto->handle($photo);
            }
        });
    }
}

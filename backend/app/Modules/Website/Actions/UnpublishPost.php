<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\Photos\PublicPhotos;
use App\Modules\Website\PublishStatus;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Takes a post off the site: it is a draft again (audited as `website.post.unpublished`), its address answers the
 * site's not-found page, and its cover's public copies are deleted after commit. A draft as stored is left as it is.
 * Decided from the post's row under its lock, not the caller's copy. Needs
 * website.manage.
 */
final readonly class UnpublishPost
{
    public function __construct(private CurrentSchool $current, private PublicPhotos $publicPhotos) {}

    public function handle(WebsitePost $post): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($post): void {
            $post->lockAsStored();
            if (! $post->isPublished()) {
                return;
            }

            $post->status = PublishStatus::Draft;
            $post->published_at = null;
            $post->save();

            if ($post->cover_photo_id !== null) {
                $this->publicPhotos->withdraw(WebsitePhoto::query()->findOrFail($post->cover_photo_id));
            }
        });
    }
}

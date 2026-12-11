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
 * Publishes a post: visitors see it at once (audited as `website.post.published`), and its cover gets its public
 * copies (written after commit). Already published as stored, nothing changes. Decided from the post's row under
 * its lock, not the caller's copy. Needs website.manage.
 */
final readonly class PublishPost
{
    public function __construct(private CurrentSchool $current, private PublicPhotos $publicPhotos) {}

    public function handle(WebsitePost $post): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($post): void {
            $post->lockAsStored();
            if ($post->isPublished()) {
                return;
            }

            $post->status = PublishStatus::Published;
            $post->published_at = now()->toImmutable();
            $post->save();

            if ($post->cover_photo_id !== null) {
                $this->publicPhotos->publish(WebsitePhoto::query()->findOrFail($post->cover_photo_id));
            }
        });
    }
}

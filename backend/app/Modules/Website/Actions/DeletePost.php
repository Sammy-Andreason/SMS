<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Deletes a post, published or not (the screen asks to confirm first; the website's delete exception, ARCHITECTURE
 * 3.4, plan N6), audited as `website.post.deleted`; its cover goes with it (DeletePhoto: withdrawn, its row deleted,
 * the stored original kept). Needs website.manage.
 */
final readonly class DeletePost
{
    public function __construct(private CurrentSchool $current, private DeletePhoto $deletePhoto) {}

    public function handle(WebsitePost $post): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($post): void {
            $cover = $post->cover_photo_id === null ? null : WebsitePhoto::query()->findOrFail($post->cover_photo_id);

            // The post first: its foreign key would refuse the photo's delete.
            $post->delete();
            if ($cover !== null) {
                $this->deletePhoto->handle($cover);
            }
        });
    }
}

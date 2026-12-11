<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Throws a page's draft away (website plan W9): the published text stays as it is and nothing is withdrawn. The
 * photos uploaded only for the draft (in it and not in the published text) are deleted (DeletePhoto; their stored
 * originals stay, N6). No draft as stored, nothing changes. Decided from the page's row under its lock. Needs
 * website.manage.
 */
final readonly class DiscardPageDraft
{
    public function __construct(private CurrentSchool $current, private DeletePhoto $deletePhoto) {}

    public function handle(WebsitePage $page): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($page): void {
            $page->lockAsStored();
            if ($page->draft === null) {
                return;
            }

            $draftOnly = array_diff(PageSchema::photoIds($page->key, $page->draft), PageSchema::photoIds($page->key, $page->published));
            $page->draft = null;
            $page->save();

            foreach (WebsitePhoto::query()->whereKey(array_values(array_unique($draftOnly)))->get() as $photo) {
                $this->deletePhoto->handle($photo);
            }
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePerson;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Deletes a person of Our People (the screen asks to confirm first; the website's delete exception, ARCHITECTURE 3.4,
 * plan N6), audited as `website.person.deleted`; their photo goes with them (DeletePhoto: withdrawn, every public
 * width deleted after commit, its row deleted, the stored original kept). Locks the group, then the person, then the
 * photo. Needs website.manage.
 */
final readonly class DeletePerson
{
    public function __construct(private CurrentSchool $current, private DeletePhoto $deletePhoto) {}

    public function handle(WebsitePerson $person): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($person): void {
            WebsitePeopleGroup::query()->lockForUpdate()->findOrFail($person->group_id);
            $stored = WebsitePerson::query()->lockForUpdate()->findOrFail($person->id);
            $photo = $stored->photo_id === null ? null : WebsitePhoto::query()->lockForUpdate()->findOrFail($stored->photo_id);

            // The person first: their foreign key would refuse the photo's delete.
            $stored->delete();
            if ($photo !== null) {
                $this->deletePhoto->handle($photo);
            }
        });
    }
}

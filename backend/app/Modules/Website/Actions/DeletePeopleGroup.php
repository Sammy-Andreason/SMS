<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Deletes an empty group of Our People (owner follow-up 2026-12-12, WR106; the screen asks to confirm first; the
 * website's delete exception, ARCHITECTURE 3.4, plan N6), audited as `website.people_group.deleted`. A group that still
 * has anyone in it, a nameless person too, is refused (`group|website.people.group_not_empty`): staff move or delete
 * them first. The group's row is locked before its people are looked for, as SavePerson locks it before adding one,
 * so no one is added between the look and the delete. The other groups keep their order (WR106). Needs
 * website.manage.
 */
final readonly class DeletePeopleGroup
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(WebsitePeopleGroup $group): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        Transactions::run(function () use ($group): void {
            $stored = WebsitePeopleGroup::query()->lockForUpdate()->findOrFail($group->id);
            if ($stored->people()->exists()) {
                throw new FieldError('group', 'website.people.group_not_empty');
            }

            $stored->delete();
        });
    }
}

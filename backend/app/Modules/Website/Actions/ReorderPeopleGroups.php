<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Positions;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Puts the school's Our People groups in the order given (positions 1, 2, ...). $groupIds must be exactly the
 * school's groups, each once; anything else is refused as `groups|website.people.groups_reorder_mismatch`, so the
 * screen reloads. Needs website.manage.
 */
final readonly class ReorderPeopleGroups
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<string>  $groupIds
     */
    public function handle(array $groupIds): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);
        $mismatch = new FieldError('groups', 'website.people.groups_reorder_mismatch');

        Positions::refuseMalformed($groupIds, $mismatch);

        Transactions::run(function () use ($groupIds, $mismatch): void {
            Positions::apply(WebsitePeopleGroup::query()->orderBy('id')->lockForUpdate()->get()->keyBy('id'), $groupIds, $mismatch);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePerson;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Puts the people of $group in the order given (positions 1, 2, ...). $personIds must be exactly the group's people,
 * each once; anything else is refused as `people|website.people.reorder_mismatch`, so the screen reloads. The group's
 * row is locked first, then its people's (the order every people Action takes). Needs website.manage.
 */
final readonly class ReorderPeople
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<string>  $personIds
     */
    public function handle(WebsitePeopleGroup $group, array $personIds): void
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);
        $mismatch = new FieldError('people', 'website.people.reorder_mismatch');

        if ($personIds === [] || count(array_unique($personIds)) !== count($personIds)) {
            throw $mismatch;
        }

        Transactions::run(function () use ($group, $personIds, $mismatch): void {
            WebsitePeopleGroup::query()->lockForUpdate()->findOrFail($group->id);
            $people = WebsitePerson::query()->where('group_id', $group->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $given = $personIds;
            sort($given);
            if ($people->keys()->sort()->values()->all() !== $given) {
                throw $mismatch;
            }

            foreach ($personIds as $index => $id) {
                $person = $people->get($id) ?? throw $mismatch;
                if ($person->position !== $index + 1) {
                    $person->position = $index + 1;
                    $person->save();
                }
            }
        });
    }
}

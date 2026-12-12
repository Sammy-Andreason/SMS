<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Writes a group of Our People (website plan W10): a new one, last in the About page's order, or $group renamed. The
 * name is trimmed, 1 to MAX_NAME characters (`name|website.people.group_name_required`, `..._too_long`). An empty group
 * is deleted by DeletePeopleGroup; a group with no named person is not shown. Needs website.manage.
 */
final readonly class SavePeopleGroup
{
    public const int MAX_NAME = 100;

    public function __construct(private CurrentSchool $current) {}

    public function handle(?WebsitePeopleGroup $group, string $name): WebsitePeopleGroup
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        $name = FieldInput::text($name, new FieldError('name', 'website.people.group_name_too_long'), self::MAX_NAME)
            ?? throw new FieldError('name', 'website.people.group_name_required');

        return Transactions::run(function () use ($group, $name): WebsitePeopleGroup {
            $group ??= new WebsitePeopleGroup;
            if (! $group->exists) {
                $last = WebsitePeopleGroup::query()->max('position');
                $group->position = (is_numeric($last) ? (int) $last : 0) + 1;
            }
            $group->name = $name;
            $group->save();

            return $group;
        });
    }
}

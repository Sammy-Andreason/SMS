<?php

declare(strict_types=1);

namespace App\Modules\People\Authorization;

use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Contracts\StaffNames as StaffNamesContract;

/** People's answer to the Platform's StaffNames: the name on the current school's staff record. */
final class StaffNames implements StaffNamesContract
{
    public function nameOf(string $staffId): ?string
    {
        $name = Staff::query()->whereKey($staffId)->value('name');

        return is_string($name) ? $name : null;
    }
}

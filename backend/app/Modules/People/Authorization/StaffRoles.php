<?php

declare(strict_types=1);

namespace App\Modules\People\Authorization;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Contracts\StaffRoleSource;

/** People's answer to the Platform's StaffRoleSource: the school roles held by a non-archived staff record. */
final class StaffRoles implements StaffRoleSource
{
    public function roleIdsFor(string $staffId): array
    {
        $active = Staff::query()->whereKey($staffId)->whereNull('archived_at')->exists();

        if (! $active) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = StaffRole::query()->where('staff_id', $staffId)->orderBy('role_id')->pluck('role_id')->all();

        return $ids;
    }
}

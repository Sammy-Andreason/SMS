<?php

declare(strict_types=1);

namespace App\Modules\People\Authorization;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Contracts\StaffRoleSource;
use App\Platform\Authorization\Role;

/** People's answer to the Platform's StaffRoleSource: the staff_roles of a non-archived staff record. */
final class StaffRoles implements StaffRoleSource
{
    public function rolesFor(string $staffId): array
    {
        $active = Staff::query()->whereKey($staffId)->whereNull('archived_at')->exists();

        if (! $active) {
            return [];
        }

        // The built-in role of each held row (the role column, kept in step with role_id); custom rows are skipped
        // until the access reads the school's roles.
        $held = StaffRole::query()->where('staff_id', $staffId)->whereNotNull('role')->get()->map(fn (StaffRole $row): ?Role => $row->role)->all();

        return array_values(array_filter(Role::staff(), fn (Role $role): bool => in_array($role, $held, true)));
    }
}

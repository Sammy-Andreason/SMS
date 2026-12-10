<?php

declare(strict_types=1);

namespace App\Modules\People\Authorization;

use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Contracts\RoleHolders as RoleHoldersContract;
use Illuminate\Database\Eloquent\Builder;

/** People's answer to the Platform's RoleHolders: read from staff_roles, in the current school. */
final class RoleHolders implements RoleHoldersContract
{
    public function activeCounts(): array
    {
        /** @var list<string> $ids */
        $ids = StaffRole::query()
            ->whereHas('staff', fn (Builder $staff): Builder => $staff->whereNull('archived_at'))
            ->pluck('role_id')
            ->all();

        return array_count_values($ids);
    }

    public function isHeld(string $roleId): bool
    {
        return StaffRole::query()->where('role_id', $roleId)->exists();
    }
}

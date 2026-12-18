<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LeavePermission;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Models\SchoolRolePermission;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who decides staff leave in the current school (plan L4, L5): every staff member not archived who holds one of the
 * school's roles, a custom one included, that holds leave.request.decide (a granted row of school_role_permissions;
 * a row the school set to false took it away).
 */
final readonly class LeaveDeciders
{
    /** @return list<string> their staff ids, in id order */
    public function staffIds(): array
    {
        $roles = SchoolRolePermission::query()
            ->where('permission', LeavePermission::REQUEST_DECIDE)
            ->where('granted', true)
            ->select('role_id');

        /** @var list<string> $ids */
        $ids = Staff::query()->active()
            ->whereHas('roles', fn (Builder $role): Builder => $role->whereIn('role_id', $roles))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        return $ids;
    }
}

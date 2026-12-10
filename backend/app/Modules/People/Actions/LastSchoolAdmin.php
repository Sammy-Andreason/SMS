<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * A school always keeps at least one non-archived school admin. Shared by SaveStaff and ArchiveStaff, inside
 * their transaction.
 *
 * The admins are the holders of the school's built-in school admin role (by role_id, whatever it is named now).
 *
 * Race-safe: it first locks the school's school_admin staff_roles rows (FOR UPDATE, in id order), so two
 * saves that could each remove an admin run one after the other. The count is a separate, later statement:
 * under READ COMMITTED it takes a fresh snapshot after the lock is granted, so it sees what the save it
 * waited for committed (a deleted admin row, or an admin's archived_at), not the state before.
 */
final readonly class LastSchoolAdmin
{
    public function __construct(private SchoolRoles $schoolRoles) {}

    /** Throws FieldError('roles', 'people.staff.last_admin') if $staff is the school's last active admin. */
    public function assertNotLast(Staff $staff): void
    {
        if (! Transactions::inTransaction()) {
            throw new LogicException('The last-admin check must run inside the saving transaction.');
        }

        $adminRoleId = $this->schoolRoles->builtIn(Role::SchoolAdmin)->id;

        StaffRole::query()->where('role_id', $adminRoleId)->orderBy('id')->lockForUpdate()->pluck('id');

        $isActiveAdmin = self::activeAdmins($adminRoleId)->where('staff_id', $staff->id)->exists();

        if ($isActiveAdmin && ! self::activeAdmins($adminRoleId)->where('staff_id', '<>', $staff->id)->exists()) {
            throw new FieldError('roles', 'people.staff.last_admin');
        }
    }

    /** @return Builder<StaffRole> */
    private static function activeAdmins(string $adminRoleId): Builder
    {
        return StaffRole::query()
            ->where('role_id', $adminRoleId)
            ->whereHas('staff', fn (Builder $staff) => $staff->whereNull('archived_at'));
    }
}

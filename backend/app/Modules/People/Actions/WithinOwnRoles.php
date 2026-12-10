<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use LogicException;

/**
 * Nobody changes a staff record that is stronger than they are (rulings R11, R12, R13). Without school.roles.manage,
 * a person may not give or take a role that grants a permission they lack, nor change the email or phone of, archive
 * or restore a staff member who holds (or is being given) such a role: no take-over of a stronger record through its
 * login. Shared by SaveStaff, ArchiveStaff and RestoreStaff, inside their transaction, before anything is written.
 *
 * Skipped when no access is bound (console, seeders, the first admin of a new school: fails open by design, R13; the
 * web paths, the staff form and the staff list's archive and restore, always have one, and a rail lists the callers),
 * for support (it acts for the school admin, R12), and for whoever holds school.roles.manage. An access bound for
 * someone other than the signed-in user is refused. A role's permissions are its stored school_role_permissions rows.
 *
 * Each Action locks the staff row first (lock()), so two changes of one record run one after the other and the roles
 * checked are the roles the write changes.
 */
final class WithinOwnRoles
{
    /**
     * Whether the check applies: an access is bound and it is neither support nor a roles manager. An access bound for
     * someone other than the signed-in user is refused outright (AuthorizationException), never skipped as if unbound
     * (phase review M5; AccessContext::requireUser's rule).
     */
    public function applies(): bool
    {
        $access = AccessContext::current();
        if ($access === null) {
            return false;
        }
        AccessContext::requireUser();

        return ! $access->has(Role::Support) && ! $access->can(PermissionRegistry::ROLES_MANAGE);
    }

    /** Whether $role grants a permission the bound access does not have. */
    public function beyond(SchoolRole $role): bool
    {
        $access = AccessContext::current();
        if ($access === null) {
            return false;
        }

        foreach ($role->grantedKeys() as $permission) {
            if (! $access->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuses giving or taking any of $changed that is beyond the actor's own.
     *
     * @param  list<SchoolRole>  $changed
     */
    public function assertMayGiveOrTake(array $changed): void
    {
        if ($this->applies() && $this->anyBeyond($changed)) {
            throw new FieldError('roles', 'people.staff.role_beyond_own');
        }
    }

    /**
     * Refuses changing the email or phone of $staff when a role they hold now, or any of $asked, is beyond the actor's
     * own.
     *
     * @param  list<SchoolRole>  $asked
     */
    public function assertMayChangeContact(Staff $staff, array $asked): void
    {
        if ($this->stronger($staff, $asked)) {
            throw new FieldError('roles', 'people.staff.role_beyond_own');
        }
    }

    /** Refuses archiving or restoring $staff when a role they hold is beyond the actor's own. */
    public function assertMayArchiveOrRestore(Staff $staff): void
    {
        if ($this->stronger($staff, [])) {
            throw new FieldError('roles', 'people.staff.beyond_own');
        }
    }

    /**
     * Locks $staff's row for the rest of the transaction, first: before the roles are read and before LastSchoolAdmin
     * locks the admin rows (one order everywhere, so no two saves wait on each other). Nothing for a new record.
     */
    public static function lock(Staff $staff): void
    {
        if (! Transactions::inTransaction()) {
            throw new LogicException('The staff row is locked inside the saving transaction.');
        }

        if ($staff->exists) {
            Staff::query()->whereKey($staff->id)->lockForUpdate()->pluck('id');
        }
    }

    /**
     * The roles $staff holds now, read fresh from the database.
     *
     * @return list<SchoolRole>
     */
    public static function held(Staff $staff): array
    {
        return array_values(StaffRole::query()->with('schoolRole')->where('staff_id', $staff->id)->get()
            ->map(fn (StaffRole $row): ?SchoolRole => $row->schoolRole)->filter()->all());
    }

    /**
     * Whether the check applies and a role $staff holds now, or one of $asked, is beyond the actor's own.
     *
     * @param  list<SchoolRole>  $asked
     */
    private function stronger(Staff $staff, array $asked): bool
    {
        return $this->applies() && $this->anyBeyond([...($staff->exists ? self::held($staff) : []), ...$asked]);
    }

    /** @param  list<SchoolRole>  $roles */
    private function anyBeyond(array $roles): bool
    {
        foreach ($roles as $role) {
            if ($this->beyond($role)) {
                return true;
            }
        }

        return false;
    }
}

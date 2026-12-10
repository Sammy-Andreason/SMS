<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use LogicException;

/**
 * Nobody changes a staff record that is stronger than they are (rulings R11, R12, R13). Without school.roles.manage,
 * a person may not give or take a role that grants a permission they lack, nor change the email or phone of, archive
 * or restore a staff member who holds (or is being given) such a role: no take-over of a stronger record through its
 * login. Shared by SaveStaff, ArchiveStaff and RestoreStaff, inside their transaction, before anything is written.
 *
 * Skipped when no access is bound (console, seeders, the first admin of a new school: fails open by design, R13; the
 * staff form, the only web path, always has one), for support (it acts for the school admin, R12), and for whoever
 * holds school.roles.manage. A role's permissions are its stored school_role_permissions rows.
 */
final class WithinOwnRoles
{
    public function applies(): bool
    {
        $access = AccessContext::current();

        return $access !== null && ! $access->has(Role::Support) && ! $access->can(PermissionRegistry::ROLES_MANAGE);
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
     * Refuses changing $staff when a role they hold now, or any of $asked, is beyond the actor's own.
     *
     * @param  list<SchoolRole>  $asked
     */
    public function assertMayChange(Staff $staff, array $asked, string $key): void
    {
        if (! $this->applies()) {
            return;
        }

        $held = $staff->exists ? self::held($staff) : [];

        if ($this->anyBeyond([...$held, ...$asked])) {
            // Spelled out, so every key a FieldError carries is a literal the translation check can find.
            throw match ($key) {
                'people.staff.role_beyond_own' => new FieldError('roles', 'people.staff.role_beyond_own'),
                'people.staff.beyond_own' => new FieldError('roles', 'people.staff.beyond_own'),
                default => new LogicException("No refusal [{$key}] for a stronger staff record."),
            };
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

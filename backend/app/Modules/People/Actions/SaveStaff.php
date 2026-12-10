<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates or updates a staff member of the current school, with their roles, in one transaction, and brings
 * their login bindings in line with their contacts (IdentityBinder::contactChanged).
 *
 * Keys of $data, each optional on update (an absent key leaves the value as it is):
 *  - name: required on create, never blank;
 *  - email: stored lowercase and trimmed; blank means none;
 *  - phone: stored as +975XXXXXXXX (Phone::normalize); blank means none; anything unparseable is refused;
 *  - staff_no: unique within the school; blank means none;
 *  - joined_on: Y-m-d or blank;
 *  - roles: list of the school's roles, each given as its school_roles id, a built-in Role or its key; synced
 *    exactly. A role of another school is not found and refused as invalid. Removing the built-in school admin
 *    role from the school's last active admin is refused (LastSchoolAdmin). A role deleted by a request that
 *    commits first is refused as invalid too (the foreign key, caught).
 * Nobody changes a record stronger than they are (WithinOwnRoles): giving or taking a role beyond the actor's own,
 * or changing the email or phone of someone who holds or is given one, is refused.
 * Every refusal is a FieldError naming the field, thrown before anything is written. An existing record's row is
 * locked first (WithinOwnRoles::lock), so the roles checked are the roles the save changes.
 */
final readonly class SaveStaff
{
    public function __construct(
        private CurrentSchool $current,
        private IdentityBinder $binder,
        private LastSchoolAdmin $lastAdmin,
        private SchoolRoles $schoolRoles,
        private WithinOwnRoles $withinOwnRoles,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Staff $staff = null): Staff
    {
        $this->current->require();

        $staff ??= new Staff;
        $attributes = self::attributes($data, $staff->exists);
        $roles = array_key_exists('roles', $data) ? $this->roles($data['roles']) : null;

        try {
            return $this->save($staff, $attributes, $roles);
        } catch (UniqueConstraintViolationException $e) {
            // Two saves checked the staff number at the same moment and the other one won. The transaction has
            // rolled back; answer as the check would have.
            if (str_contains($e->getMessage(), 'staff_no')) {
                throw new FieldError('staff_no', 'people.staff.staff_no_taken');
            }

            throw $e;
        } catch (QueryException $e) {
            // A role given here was deleted by another request that committed first (DeleteSchoolRole): the
            // staff_roles insert waited on the role's row, then found it gone. Answer as an unknown role.
            if (Violation::is($e, 'staff_roles_school_id_role_id_foreign')) {
                throw new FieldError('roles', 'people.staff.role_invalid');
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, string|null>  $attributes
     * @param  list<SchoolRole>|null  $roles
     */
    private function save(Staff $staff, array $attributes, ?array $roles): Staff
    {
        return DB::transaction(function () use ($staff, $attributes, $roles): Staff {
            WithinOwnRoles::lock($staff);
            $this->assertWithinOwnRoles($staff, $attributes, $roles);

            if ($staff->exists && $roles !== null && ! self::holdsAdmin($roles)) {
                $this->lastAdmin->assertNotLast($staff);
            }

            $staffNo = $attributes['staff_no'] ?? null;
            if (is_string($staffNo) && Staff::query()->where('staff_no', $staffNo)->whereKeyNot($staff->getKey())->exists()) {
                throw new FieldError('staff_no', 'people.staff.staff_no_taken');
            }

            $oldEmail = $staff->exists ? $staff->email : null;
            $oldPhone = $staff->exists ? $staff->phone : null;

            $staff->fill($attributes)->save();

            if ($roles !== null) {
                $this->syncRoles($staff, $roles);
            }

            $this->binder->contactChanged(SubjectKind::Staff, $staff->id, $oldEmail, $oldPhone, $staff->email, $staff->phone);

            return $staff;
        });
    }

    /**
     * The roles given or taken must be within the actor's own; so must every role of an existing record whose email
     * or phone changes, so nobody is bound to a stronger record by IdentityBinder::contactChanged.
     *
     * @param  array<string, string|null>  $attributes
     * @param  list<SchoolRole>|null  $roles
     */
    private function assertWithinOwnRoles(Staff $staff, array $attributes, ?array $roles): void
    {
        if (! $this->withinOwnRoles->applies()) {
            return;
        }

        if ($roles !== null) {
            $held = $staff->exists ? WithinOwnRoles::held($staff) : [];
            $this->withinOwnRoles->assertMayGiveOrTake([...self::without($roles, $held), ...self::without($held, $roles)]);
        }

        $contactChanges = $staff->exists && (
            (array_key_exists('email', $attributes) && $attributes['email'] !== $staff->email)
            || (array_key_exists('phone', $attributes) && $attributes['phone'] !== $staff->phone)
        );

        if ($contactChanges) {
            $this->withinOwnRoles->assertMayChangeContact($staff, $roles ?? []);
        }
    }

    /**
     * @param  list<SchoolRole>  $roles
     */
    private function syncRoles(Staff $staff, array $roles): void
    {
        $ids = array_map(fn (SchoolRole $role): string => $role->id, $roles);

        // One by one, so each removed role is audited (a query-level delete fires no model events).
        foreach ($staff->roles()->whereNotIn('role_id', $ids)->get() as $row) {
            $row->delete();
        }

        foreach ($ids as $id) {
            StaffRole::query()->firstOrCreate(['staff_id' => $staff->id, 'role_id' => $id]);
        }
    }

    /** @param  list<SchoolRole>  $roles */
    private static function holdsAdmin(array $roles): bool
    {
        foreach ($roles as $role) {
            if ($role->built_in === Role::SchoolAdmin) {
                return true;
            }
        }

        return false;
    }

    /**
     * The roles of $roles that are not in $others.
     *
     * @param  list<SchoolRole>  $roles
     * @param  list<SchoolRole>  $others
     * @return list<SchoolRole>
     */
    private static function without(array $roles, array $others): array
    {
        $otherIds = array_map(fn (SchoolRole $role): string => $role->id, $others);

        return array_values(array_filter($roles, fn (SchoolRole $role): bool => ! in_array($role->id, $otherIds, true)));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private static function attributes(array $data, bool $exists): array
    {
        $attributes = [];

        if (array_key_exists('name', $data) || ! $exists) {
            $name = FieldInput::text($data['name'] ?? null, new FieldError('name', 'people.staff.name_invalid'));
            $attributes['name'] = $name ?? throw new FieldError('name', 'people.staff.name_required');
        }

        if (array_key_exists('email', $data)) {
            $attributes['email'] = FieldInput::email($data['email'], new FieldError('email', 'people.staff.email_invalid'));
        }

        if (array_key_exists('phone', $data)) {
            $attributes['phone'] = FieldInput::phone($data['phone'], new FieldError('phone', 'people.staff.phone_invalid'));
        }

        if (array_key_exists('staff_no', $data)) {
            $attributes['staff_no'] = FieldInput::text($data['staff_no'], new FieldError('staff_no', 'people.staff.staff_no_invalid'));
        }

        if (array_key_exists('joined_on', $data)) {
            $attributes['joined_on'] = FieldInput::date($data['joined_on'], new FieldError('joined_on', 'people.staff.joined_on_invalid'));
        }

        return $attributes;
    }

    /**
     * Each item a school_roles id, a built-in staff Role or its key, of the current school (row-level security hides
     * another school's roles, so their ids are not found).
     *
     * @return list<SchoolRole> no duplicates, in the order first given
     */
    private function roles(mixed $value): array
    {
        if (! is_array($value)) {
            throw new FieldError('roles', 'people.staff.role_invalid');
        }

        $roles = [];
        foreach ($value as $item) {
            $role = $this->role($item) ?? throw new FieldError('roles', 'people.staff.role_invalid');
            $roles[$role->id] = $role;
        }

        return array_values($roles);
    }

    private function role(mixed $item): ?SchoolRole
    {
        $builtIn = $item instanceof Role ? $item : (is_string($item) ? Role::tryFrom($item) : null);

        if ($builtIn !== null) {
            return $builtIn->isStaff() ? $this->schoolRoles->builtIn($builtIn) : null;
        }

        // Checked first: a string that is not a uuid would fail the query and abort the transaction.
        return is_string($item) && Str::isUuid($item) ? SchoolRole::query()->find($item) : null;
    }
}

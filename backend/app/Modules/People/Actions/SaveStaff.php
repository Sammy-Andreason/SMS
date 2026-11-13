<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Phone;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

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
 *  - roles: list of staff roles (Role or its value); synced exactly. Removing school_admin from the school's
 *    last active admin is refused (LastSchoolAdmin).
 * Every refusal is a FieldError naming the field, thrown before anything is written.
 */
final readonly class SaveStaff
{
    public function __construct(
        private CurrentSchool $current,
        private IdentityBinder $binder,
        private LastSchoolAdmin $lastAdmin,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Staff $staff = null): Staff
    {
        $this->current->require();

        $staff ??= new Staff;
        $attributes = self::attributes($data, $staff->exists);
        $roles = array_key_exists('roles', $data) ? self::roles($data['roles']) : null;

        try {
            return $this->save($staff, $attributes, $roles);
        } catch (UniqueConstraintViolationException $e) {
            // Two saves checked the staff number at the same moment and the other one won. The transaction has
            // rolled back; answer as the check would have.
            if (str_contains($e->getMessage(), 'staff_no')) {
                throw new FieldError('staff_no', 'people.staff.staff_no_taken');
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, string|null>  $attributes
     * @param  list<Role>|null  $roles
     */
    private function save(Staff $staff, array $attributes, ?array $roles): Staff
    {
        return DB::transaction(function () use ($staff, $attributes, $roles): Staff {
            if ($staff->exists && $roles !== null && ! in_array(Role::SchoolAdmin, $roles, true)) {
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
     * @param  list<Role>  $roles
     */
    private function syncRoles(Staff $staff, array $roles): void
    {
        $values = array_map(fn (Role $role): string => $role->value, $roles);

        // One by one, so each removed role is audited (a query-level delete fires no model events).
        foreach ($staff->roles()->whereNotIn('role', $values)->get() as $role) {
            $role->delete();
        }

        foreach ($roles as $role) {
            StaffRole::query()->firstOrCreate(['staff_id' => $staff->id, 'role' => $role]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private static function attributes(array $data, bool $exists): array
    {
        $attributes = [];

        if (array_key_exists('name', $data) || ! $exists) {
            $name = self::text($data['name'] ?? null, new FieldError('name', 'people.staff.name_invalid'));
            $attributes['name'] = $name ?? throw new FieldError('name', 'people.staff.name_required');
        }

        if (array_key_exists('email', $data)) {
            $attributes['email'] = self::email($data['email']);
        }

        if (array_key_exists('phone', $data)) {
            $attributes['phone'] = self::phone($data['phone']);
        }

        if (array_key_exists('staff_no', $data)) {
            $attributes['staff_no'] = self::text($data['staff_no'], new FieldError('staff_no', 'people.staff.staff_no_invalid'));
        }

        if (array_key_exists('joined_on', $data)) {
            $attributes['joined_on'] = self::date($data['joined_on']);
        }

        return $attributes;
    }

    /** Trimmed, or null when blank. Throws $invalid for anything that is not text. */
    private static function text(mixed $value, FieldError $invalid): ?string
    {
        if ($value !== null && ! is_string($value)) {
            throw $invalid;
        }

        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }

    private static function email(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return (is_string($value) ? Identifier::normalizeEmail($value) : null)
            ?? throw new FieldError('email', 'people.staff.email_invalid');
    }

    private static function phone(mixed $value): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        $phone = is_string($value) || is_int($value) ? Phone::normalize($value) : null;

        return $phone ?? throw new FieldError('phone', 'people.staff.phone_invalid');
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $value;
        }

        throw new FieldError('joined_on', 'people.staff.joined_on_invalid');
    }

    /**
     * @return list<Role> staff roles, in Role case order, no duplicates
     */
    private static function roles(mixed $value): array
    {
        if (! is_array($value)) {
            throw new FieldError('roles', 'people.staff.role_invalid');
        }

        $roles = [];
        foreach ($value as $item) {
            $role = $item instanceof Role ? $item : (is_string($item) ? Role::tryFrom($item) : null);

            if ($role === null || ! $role->isStaff()) {
                throw new FieldError('roles', 'people.staff.role_invalid');
            }

            $roles[] = $role;
        }

        return array_values(array_filter(Role::staff(), fn (Role $role): bool => in_array($role, $roles, true)));
    }
}

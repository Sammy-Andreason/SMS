<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\EmploymentType;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBreakSwitch;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Support\CidHasher;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\SmsSwitch;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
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
 *    A staff member who holds a role needs one, since sign-in codes go by email alone (SmsSwitch): refused when the
 *    email or the roles are given and the record would hold a role with no email;
 *  - phone: stored as +975XXXXXXXX (Phone::normalize); blank means none; anything unparseable is refused;
 *  - staff_no: unique within the school; blank means none;
 *  - joined_on, contract_ends_on, probation_ends_on: Y-m-d or blank;
 *  - cid: free text as a student's (CidHasher::parse), stored encrypted with its blind index and never logged; unique
 *    among the school's staff; blank clears it. Changing it needs people.staff.private (T5), checked before it is
 *    looked up, so the refusal never says whether another staff member holds it. With no access bound (console,
 *    seeders) the check is skipped, as WithinOwnRoles is (T62). The stored CID given again is no change;
 *  - employment_type: an EmploymentType or its value, or blank (T6);
 *  - qualifications: free text of at most 2,000 characters, or blank;
 *  - works_during_breaks: yes or no (FieldInput::bool), whether their working days run through student breaks. Blank
 *    is the same as absent: an existing record keeps what it has, and a new one gets the default, no when the roles
 *    it is created with hold the built-in facilitator role and yes otherwise (design 2026-12-18). A later change of
 *    roles never changes it. Each setting is also written to the history (StaffBreakSwitch, review I1), which is what
 *    decides a day (recordSwitch): a new person's from the school's today, or from their joining date when that is
 *    still to come; a change from the school's today (or from their latest row's day, when that is still to come).
 *    So no setting reaches into the past, and each holds from its day on. The value already stored, given again, writes
 *    nothing;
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
        private SchoolClock $clock,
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
        if (! $staff->exists && ! array_key_exists('works_during_breaks', $attributes)) {
            $attributes['works_during_breaks'] = ! self::holds($roles ?? [], Role::Facilitator);
        }

        try {
            return $this->save($staff, $attributes, $roles);
        } catch (UniqueConstraintViolationException $e) {
            // Two saves checked the staff number or the CID at the same moment and the other one won. The transaction
            // has rolled back; answer as the check would have. Decided on the index the database named: an insert's
            // statement lists staff_no and cid_hash both, whichever index refused it (N6).
            if (Violation::is($e, 'staff_school_id_staff_no_unique')) {
                throw new FieldError('staff_no', 'people.staff.staff_no_taken');
            }

            if (Violation::is($e, 'staff_school_id_cid_hash_unique')) {
                throw new FieldError('cid', 'people.staff.cid_taken');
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
     * @param  array<string, mixed>  $attributes
     * @param  list<SchoolRole>|null  $roles
     */
    private function save(Staff $staff, array $attributes, ?array $roles): Staff
    {
        return DB::transaction(function () use ($staff, $attributes, $roles): Staff {
            WithinOwnRoles::lock($staff);
            $this->assertWithinOwnRoles($staff, $attributes, $roles);

            if ($staff->exists && $roles !== null && ! self::holds($roles, Role::SchoolAdmin)) {
                $this->lastAdmin->assertNotLast($staff);
            }

            self::checkEmail($staff, $attributes, $roles);
            $attributes = self::checkCid($staff, $attributes);

            $staffNo = $attributes['staff_no'] ?? null;
            if (is_string($staffNo) && Staff::query()->where('staff_no', $staffNo)->whereKeyNot($staff->getKey())->exists()) {
                throw new FieldError('staff_no', 'people.staff.staff_no_taken');
            }

            // IdentityBinder::contactChanged keeps the old values in its signature but works from the stored record, so
            // they change nothing it does (its own docblock): their ternaries are ignored by the mutation run.
            $oldEmail = $staff->exists ? $staff->email : null; // @pest-mutate-ignore: TernaryNegated
            $oldPhone = $staff->exists ? $staff->phone : null; // @pest-mutate-ignore: TernaryNegated

            // The switch is set here alone, with its history rows. Compared with the row as stored, under its lock.
            $worksBreaks = $attributes['works_during_breaks'] ?? null;
            unset($attributes['works_during_breaks']);
            $stored = $staff->exists ? (bool) Staff::query()->whereKey($staff->id)->value('works_during_breaks') : null;
            $setsSwitch = is_bool($worksBreaks) && $worksBreaks !== $stored;

            $staff->fill($attributes);
            if ($setsSwitch) {
                // The stored value is the other one, whatever a model loaded earlier says: so the save writes, and audits, the change.
                $staff->works_during_breaks = ! $worksBreaks;
                $staff->syncOriginalAttribute('works_during_breaks');
                $staff->works_during_breaks = $worksBreaks;
            }
            $staff->save();

            $this->recordSwitch($staff, $setsSwitch ? $worksBreaks : $stored, $setsSwitch, $stored === null);

            if ($roles !== null) {
                $this->syncRoles($staff, $roles);
            }

            $this->binder->contactChanged(SubjectKind::Staff, $staff->id, $oldEmail, $oldPhone, $staff->email, $staff->phone);

            return $staff;
        });
    }

    /**
     * The history of the switch after a save (StaffBreakSwitch), under the staff row lock. $value is the switch as now
     * stored. The first day a row may take effect is the school's today, or the joining date when that is still to
     * come: never a day already past, so no past day changes (as the history's own migration dates its rows).
     *  - A new person's first row is dated that day.
     *  - A change is dated today, or the day of their latest row when that is still to come: else that row would undo
     *    the change when its day arrives (the latest written wins on a shared day).
     *  - When every row is dated after that day (a joining date still to come was moved earlier, or cleared), the
     *    stored value is written again from that day, so the record's value is true from then on.
     */
    private function recordSwitch(Staff $staff, ?bool $value, bool $changed, bool $isNew): void
    {
        $today = $this->clock->today()->toDateString();
        $starts = max($today, $staff->joined_on?->toDateString() ?? $today);
        $rows = StaffBreakSwitch::query()->where('staff_id', $staff->id);
        $write = fn (string $from) => StaffBreakSwitch::query()->create(['staff_id' => $staff->id, 'works_during_breaks' => $value, 'effective_from' => $from]);

        if ($isNew) {
            $write($starts);

            return;
        }

        $earliest = $rows->clone()->min('effective_from');
        if ($changed) {
            $latest = $rows->clone()->max('effective_from');
            $write(max($today, is_string($latest) ? $latest : $today));
        }
        if (is_string($earliest) && $earliest > $starts) {
            $write($starts);
        }
    }

    /**
     * The roles given or taken must be within the actor's own; so must every role of an existing record whose email
     * or phone changes, so nobody is bound to a stronger record by IdentityBinder::contactChanged.
     *
     * @param  array<string, mixed>  $attributes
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

        // The roles the record holds now; a role given here that it does not hold was checked just above, with the
        // same refusal.
        if ($contactChanges) {
            $this->withinOwnRoles->assertMayChangeContact($staff, []);
        }
    }

    /**
     * Whoever holds a role signs in, by a code sent to their email. A record stored without one is left alone by a
     * save that gives neither its email nor its roles.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<SchoolRole>|null  $roles
     */
    private static function checkEmail(Staff $staff, array $attributes, ?array $roles): void
    {
        if (SmsSwitch::on() || (! array_key_exists('email', $attributes) && $roles === null)) {
            return;
        }

        $email = array_key_exists('email', $attributes) ? $attributes['email'] : $staff->email;
        $holdsRole = $roles === null ? $staff->exists && $staff->roles()->exists() : $roles !== [];

        if ($email === null && $holdsRole) {
            throw new FieldError('email', 'people.staff.email_required');
        }
    }

    /**
     * The attributes with the CID left out when it is no change (the stored one again, re-encrypted, would audit a
     * change; blank when there is none). A CID sent by a bound access without people.staff.private is refused first,
     * before it is compared or looked up, so the answer never tells a right guess from a wrong one (phase review M6).
     * Then a CID another staff member of the school holds is refused.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function checkCid(Staff $staff, array $attributes): array
    {
        if (! array_key_exists('cid', $attributes)) {
            return $attributes;
        }

        $access = AccessContext::current();
        if ($access !== null && ! $access->can('people.staff.private')) {
            throw new FieldError('cid', 'people.staff.cid_not_allowed');
        }

        $cid = $attributes['cid'];
        if (is_string($cid) ? $staff->cidIs($cid) : $staff->cid_hash === null) {
            unset($attributes['cid']);
        } elseif (is_string($cid) && $staff->cidTakenByAnother($cid)) {
            throw new FieldError('cid', 'people.staff.cid_taken');
        }

        return $attributes;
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

    /**
     * Whether one of $roles is the school's built-in $builtIn role.
     *
     * @param  list<SchoolRole>  $roles
     */
    private static function holds(array $roles, Role $builtIn): bool
    {
        foreach ($roles as $role) {
            if ($role->built_in === $builtIn) {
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
     * @return array<int, SchoolRole> spread into a list by its caller
     */
    private static function without(array $roles, array $others): array
    {
        $otherIds = array_map(fn (SchoolRole $role): string => $role->id, $others);

        return array_filter($roles, fn (SchoolRole $role): bool => ! in_array($role->id, $otherIds, true));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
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

        if (array_key_exists('cid', $data)) {
            $attributes['cid'] = CidHasher::parse($data['cid'], new FieldError('cid', 'people.staff.cid_invalid'));
        }

        if (array_key_exists('employment_type', $data)) {
            $type = $data['employment_type'];
            $attributes['employment_type'] = $type === null || $type === ''
                ? null
                : FieldInput::enum($type, EmploymentType::class, new FieldError('employment_type', 'people.staff.employment_type_invalid'));
        }

        if (array_key_exists('contract_ends_on', $data)) {
            $attributes['contract_ends_on'] = FieldInput::date($data['contract_ends_on'], new FieldError('contract_ends_on', 'people.staff.contract_ends_on_invalid'));
        }

        if (array_key_exists('probation_ends_on', $data)) {
            $attributes['probation_ends_on'] = FieldInput::date($data['probation_ends_on'], new FieldError('probation_ends_on', 'people.staff.probation_ends_on_invalid'));
        }

        if (array_key_exists('qualifications', $data)) {
            $attributes['qualifications'] = FieldInput::text($data['qualifications'], new FieldError('qualifications', 'people.staff.qualifications_invalid'), FieldInput::MAX_LONG_TEXT);
        }

        $worksBreaks = $data['works_during_breaks'] ?? null;
        if ($worksBreaks !== null && $worksBreaks !== '') {
            $attributes['works_during_breaks'] = FieldInput::bool($worksBreaks, new FieldError('works_during_breaks', 'people.staff.works_during_breaks_invalid'));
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

        // Keyed by id only to drop a role given twice. Every reader iterates the list or spreads it, so the keys are
        // never read: the unwrapped mutant is ignored.
        return array_values($roles); // @pest-mutate-ignore: UnwrapArrayValues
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

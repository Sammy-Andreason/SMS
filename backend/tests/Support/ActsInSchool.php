<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Test helper: work inside a school, and make users who hold a role in one.
 */
final class ActsInSchool
{
    public static function as(School $school): School
    {
        app(CurrentSchool::class)->set($school);

        return $school;
    }

    /**
     * Stands in for the web tenant middleware in a Livewire::test() (which runs no middleware): makes $school
     * current, signs $user in and binds what they are there. Leave the school with none().
     */
    public static function signedIn(School $school, User $user): AccessContext
    {
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);

        $access = app(SchoolAccess::class)->resolve($user, $school);
        app()->instance(AccessContext::class, $access);

        return $access;
    }

    /**
     * Signs in, for Livewire::test(), a platform owner under a real support grant in $school (userWithRole(Support)),
     * or $user given the support access as it is: the school admin's manage permissions, but not
     * school.section.edit_closed, health or partnership.
     */
    public static function asSupport(School $school, ?User $user = null): User
    {
        if ($user === null) {
            $user = self::userWithRole($school, Role::Support);
            self::signedIn($school, $user);

            return $user;
        }

        self::signedIn($school, $user);
        app()->instance(AccessContext::class, AccessContext::support($user->id, app(PermissionRegistry::class)));

        return $user;
    }

    /** A school admin of $school, signed in for Livewire::test(). */
    public static function setupAdmin(School $school): User
    {
        $user = self::userWithRole($school, Role::SchoolAdmin);
        self::signedIn($school, $user);

        return $user;
    }

    /** Signs in, for Livewire::test() and the Actions, a new accountant of $school (who keeps its chart: ledger.setup.manage). */
    public static function accountant(School $school): User
    {
        $user = self::userWithRole($school, Role::Accountant);
        self::signedIn($school, $user);

        return $user;
    }

    /** The staff record carrying $email in $school (the one userWithRole made). Call outside any school. */
    public static function staffOf(School $school, string $email): Staff
    {
        return app(CurrentSchool::class)->run($school, fn (): Staff => Staff::query()->where('email', $email)->firstOrFail());
    }

    public static function none(): void
    {
        app(CurrentSchool::class)->clear();
    }

    /**
     * Removes a school's audit events that a test really committed (race tests on extra connections). The app role
     * cannot delete them, by design, and they block deleting the school; the owner connection can, as that school.
     */
    public static function purgeAudit(School $school): void
    {
        DB::connection('pgsql_owner')->transaction(function () use ($school): void {
            $connection = DB::connection('pgsql_owner');
            $connection->select("select set_config('app.school_id', ?, true)", [$school->id]);
            $connection->table('audit_events')->delete();
        });
    }

    /**
     * Removes a school's committed roles (BuiltInRoles seeds five for every school a race test commits) and the
     * staff_roles rows that point at them, which block deleting the school. On the owner connection, as that school.
     */
    public static function purgeRoles(School $school): void
    {
        DB::connection('pgsql_owner')->transaction(function () use ($school): void {
            $connection = DB::connection('pgsql_owner');
            $connection->select("select set_config('app.school_id', ?, true)", [$school->id]);
            $connection->table('staff_roles')->delete();
            $connection->table('school_role_permissions')->delete();
            $connection->table('school_roles')->delete();
        });
    }

    /**
     * Removes a school's committed history of "works during student breaks": every staff member has a row, it is
     * insert-only, and it blocks deleting the staff. On the owner connection with BlueprintMacros::PURGE_FACTS on, as
     * that school. Call before deleting staff a race test really committed.
     */
    public static function purgeBreakSwitches(School $school): void
    {
        $connection = DB::connection('pgsql_owner');
        $connection->transaction(function () use ($connection, $school): void {
            $connection->select('select set_config(?, ?, true)', [BlueprintMacros::PURGE_FACTS, 'on']);
            $connection->select("select set_config('app.school_id', ?, true)", [$school->id]);
            $connection->table('staff_break_switches')->delete();
        });
    }

    /**
     * Removes rows a race test really committed to insert-only tables, then the school's roles (purgeRoles) and the
     * school. The app role cannot, by design, and neither can the owner unless BlueprintMacros::PURGE_FACTS is on for
     * its transaction (the insert-only trigger checks both). $tables are deleted in the order given: children first.
     * The staff's break-switch history goes first of all (purgeBreakSwitches), so 'staff' may be listed as before.
     * The school's other rows (audit events included: purgeAudit) must be gone already.
     *
     * @param  list<string>  $tables
     */
    public static function purgeFacts(School $school, array $tables): void
    {
        self::purgeRoles($school);
        self::purgeBreakSwitches($school);
        $connection = DB::connection('pgsql_owner');
        $connection->transaction(function () use ($connection, $school, $tables): void {
            $connection->select('select set_config(?, ?, true)', [BlueprintMacros::PURGE_FACTS, 'on']);
            $connection->select("select set_config('app.school_id', ?, true)", [$school->id]);
            foreach ($tables as $table) {
                $connection->table($table)->delete();
            }
            $connection->table('schools')->where('id', $school->id)->delete();
        });
    }

    /**
     * A user holding $role in $school, bound the real way: the school has a record carrying the email, then the
     * person proves it (IdentityBinder::onVerified). Call outside any school and transaction. Passing the same
     * email for two schools gives one user with a binding in each. Support is a new platform owner and an active
     * support grant in $school (the email is unused).
     */
    public static function userWithRole(School $school, Role $role, ?string $email = null): User
    {
        $email ??= 'u'.Str::lower(Str::random(12)).'@example.com';

        if ($role === Role::Support) {
            // No school record gives Support: a platform owner holds it while the school has an active grant.
            $owner = User::factory()->platformOwner()->create();
            // One open grant per school (support_grants_one_open): a second support user shares it.
            app(CurrentSchool::class)->run($school, fn (): SupportGrant => SupportGrant::query()->active()->first() ?? SupportGrant::factory()->create());

            return $owner;
        }

        app(CurrentSchool::class)->run($school, function () use ($role, $email): void {
            if ($role->isStaff()) {
                // As SaveStaff's default would set it: a facilitator does not work during student breaks, the others do.
                $staff = Staff::factory()->create(['email' => $email, 'works_during_breaks' => $role !== Role::Facilitator]);
                StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);
            } elseif ($role === Role::Parent) {
                // A guardian is a parent only with a child here (ParentRoleSource).
                Guardian::factory()->withChild()->create(['email' => $email]);
            } elseif ($role === Role::Student) {
                Student::factory()->create(['email' => $email, 'login_enabled' => true]);
            } else {
                throw new LogicException("No school record gives the [{$role->value}] role.");
            }
        });

        $identifier = Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}");

        return app(IdentityBinder::class)->onVerified($identifier);
    }

    /**
     * A staff member of $school holding only a role of the school's own (a custom role, as the Roles screen makes one)
     * granted exactly $permissions, bound the real way as userWithRole() binds. Call outside any school and transaction.
     *
     * @param  list<string>  $permissions
     */
    public static function userWithCustomRole(School $school, array $permissions, string $name = 'Director'): User
    {
        $email = 'r'.Str::lower(Str::random(12)).'@example.com';
        app(CurrentSchool::class)->run($school, function () use ($permissions, $name, $email): void {
            $role = SchoolRole::query()->where('name', $name)->first() ?? SchoolRole::factory()->create(['name' => $name]);
            foreach ($permissions as $permission) {
                SchoolRolePermission::query()->firstOrCreate(['role_id' => $role->id, 'permission' => $permission], ['granted' => true]);
            }
            $staff = Staff::factory()->create(['email' => $email]);
            StaffRole::factory()->forRole($role)->create(['staff_id' => $staff->id]);
        });

        $identifier = Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}");

        return app(IdentityBinder::class)->onVerified($identifier);
    }

    /**
     * The roles a school record gives (a staff role, a guardian, a student): every role but Support, which no staff
     * role edit or other record can give (Task 8 carry, asserted in StaffActionsTest).
     *
     * @return list<Role>
     */
    public static function grantableRoles(): array
    {
        $roles = [];
        foreach (Role::cases() as $role) {
            if ($role !== Role::Support) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    /**
     * Every role userWithRole can make a user for: the grantable roles, and Support through a support grant to a
     * platform owner. The role x route matrix walks these.
     *
     * @return list<Role>
     */
    public static function testableRoles(): array
    {
        return [...self::grantableRoles(), Role::Support];
    }
}

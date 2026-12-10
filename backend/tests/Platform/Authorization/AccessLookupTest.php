<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ActsInSchool;
use Tests\Support\SourceFile;

/** How many queries $callback runs: the query log, switched on for it alone and emptied after. */
function queriesRunBy(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $callback();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

/** The number of queries SchoolAccess::resolve runs for $user in $school. */
function resolveQueryCount(School $school, User $user): int
{
    ActsInSchool::as($school);
    $counted = queriesRunBy(fn () => app(SchoolAccess::class)->resolve($user, $school));
    ActsInSchool::none();

    return $counted;
}

/** A user whose one staff record in $school holds $roles. */
function staffUserWith(School $school, string $email, Role ...$roles): User
{
    inSchool($school, function () use ($email, $roles): void {
        $staff = Staff::factory()->create(['email' => $email]);
        foreach ($roles as $role) {
            StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);
        }
    });

    return app(IdentityBinder::class)->onVerified(identifierOf($email));
}

it('looks up a person\'s permissions in a fixed number of queries, however many roles they hold', function (): void {
    $school = School::factory()->create();
    $one = staffUserWith($school, 'one-role@example.com', Role::Facilitator);
    $four = staffUserWith($school, 'four-roles@example.com', Role::Principal, Role::Accountant, Role::Facilitator, Role::Librarian);

    expect(resolveQueryCount($school, $four))->toBe(resolveQueryCount($school, $one));
});

it('resolves a one-role staff user in exactly one query more than before this task', function (): void {
    $school = School::factory()->create();
    $user = staffUserWith($school, 'counted@example.com', Role::Facilitator);

    // Before Task 6: 5 (verified identifiers, bindings, the record's contact, the staff record is active, its roles).
    // Now one more: the roles' granted permissions (SchoolRoles::grantsOf).
    expect(resolveQueryCount($school, $user))->toBe(6);
});

it('answers 500 gate checks without a single query', function (): void {
    $school = School::factory()->create();
    $user = ActsInSchool::userWithRole($school, Role::SchoolAdmin);
    ActsInSchool::signedIn($school, $user);
    $permissions = array_keys(app(PermissionRegistry::class)->permissions());

    $checks = 0;
    $queries = queriesRunBy(function () use ($permissions, &$checks): void {
        while ($checks < 500) {
            foreach ($permissions as $permission) {
                Gate::allows($permission);
                $checks++;
            }
        }
    });

    expect($queries)->toBe(0)->and($checks)->toBeGreaterThanOrEqual(500);
    ActsInSchool::none();
});

it('sees a permission removed from a role on the very next resolve, with no cache', function (): void {
    $school = School::factory()->create();
    $user = ActsInSchool::userWithRole($school, Role::Principal);

    expect(ActsInSchool::signedIn($school, $user)->can('school.structure.view'))->toBeTrue();
    ActsInSchool::none();

    inSchool($school, fn (): int => SchoolRolePermission::query()
        ->where('role_id', app(SchoolRoles::class)->builtIn(Role::Principal)->id)
        ->where('permission', 'school.structure.view')
        ->update(['granted' => false]));

    $access = ActsInSchool::signedIn($school, $user);
    expect($access->can('school.structure.view'))->toBeFalse()
        ->and(Gate::forUser($user)->allows('school.structure.view'))->toBeFalse()
        ->and($access->roles)->toBe([Role::Principal]);
    ActsInSchool::none();
});

it('only SchoolAccess and AccessContext construct an AccessContext in app/', function (): void {
    $constructing = [];
    foreach (SourceFile::in(['app']) as $file) {
        if ($file->constructions(AccessContext::class, 0) !== []) {
            $constructing[] = $file->path;
        }
    }

    // SchoolAccess must be found (the scan is not empty); AccessContext's own `new self` is not seen and is allowed.
    expect($constructing)->toContain('app/Platform/Authorization/SchoolAccess.php')
        ->and(array_diff($constructing, ['app/Platform/Authorization/SchoolAccess.php', 'app/Platform/Authorization/AccessContext.php']))->toBe([]);
});

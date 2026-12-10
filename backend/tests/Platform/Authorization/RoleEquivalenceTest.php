<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\BuiltInRoles;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Owner\Actions\CreateSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ActsInSchool;

/** A school made the way the owner makes one: CreateSchool, whose School::created listener seeds the built-in roles. */
function schoolMadeByCreateSchool(): School
{
    Auth::guard('web')->setUser(platformOwner());
    $school = app(CreateSchool::class)->handle('Equivalence School', 'equivalence-school', 'Asia/Thimphu', 'Pema', 'equivalence-admin@example.com', null);
    Auth::guard('web')->logout();

    return $school;
}

/** A school that existed before roles were data: made quietly, then seeded as the Task 2 migration does. */
function schoolSeededLikeTheMigration(): School
{
    $school = School::factory()->createQuietly();
    app(BuiltInRoles::class)->seedEverySchool();

    return $school->refresh();
}

/**
 * Walks every registered permission through the Gate for $user (signed in with their access bound) and expects
 * exactly the permissions $expected says.
 *
 * @param  callable(string): bool  $expected
 */
function expectGatesFor(User $user, callable $expected, string $label): void
{
    foreach (array_keys(app(PermissionRegistry::class)->permissions()) as $permission) {
        expect(Gate::forUser($user)->allows($permission))->toBe($expected($permission), "{$label} {$permission}");
    }
}

/**
 * Whether any of $roles is granted $permission in the permission registry.
 *
 * @param  list<Role>  $roles
 */
function registryAllowsAny(array $roles, string $permission): bool
{
    foreach ($roles as $role) {
        if (app(PermissionRegistry::class)->allows($role, $permission)) {
            return true;
        }
    }

    return false;
}

it('answers every gate for every built-in role exactly as the permission registry maps it', function (string $made): void {
    $school = $made === 'create' ? schoolMadeByCreateSchool() : schoolSeededLikeTheMigration();

    foreach (Role::staff() as $role) {
        $email = "equivalence-{$role->value}@example.com";
        $user = ActsInSchool::userWithRole($school, $role, $email);
        $staff = ActsInSchool::staffOf($school, $email);
        ActsInSchool::signedIn($school, $user);

        expectGatesFor($user, fn (string $permission): bool => registryAllowsAny([$role], $permission), $role->value);

        $access = AccessContext::current();
        expect($access?->roles)->toBe([$role])
            ->and($access?->staffId)->toBe($staff->id)
            ->and($access?->isStaff())->toBeTrue()
            ->and($access?->hasAnyRole())->toBeTrue()
            ->and($access?->isSupportOnly())->toBeFalse();
        ActsInSchool::none();
    }
})->with(['create', 'migration']);

it('leaves parent, student and support exactly as the registry grants them', function (): void {
    $school = School::factory()->create();

    foreach ([Role::Parent, Role::Student, Role::Support] as $role) {
        $user = ActsInSchool::userWithRole($school, $role);
        ActsInSchool::signedIn($school, $user);

        expectGatesFor($user, fn (string $permission): bool => registryAllowsAny([$role], $permission), $role->value);

        $access = AccessContext::current();
        expect($access?->roles)->toBe([$role])
            ->and($access?->staffId)->toBeNull()
            ->and($access?->hasAnyRole())->toBeTrue()
            ->and($access?->isStaff())->toBe($role === Role::Support)
            ->and($access?->isSupportOnly())->toBe($role === Role::Support);
        ActsInSchool::none();
    }
});

it('gives a person holding two built-in roles the union of both', function (): void {
    $school = School::factory()->create();
    $staff = inSchool($school, function (): Staff {
        $staff = Staff::factory()->create(['email' => 'two-roles@example.com']);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Librarian]);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Accountant]);

        return $staff;
    });
    $user = app(IdentityBinder::class)->onVerified(identifierOf('two-roles@example.com'));

    $access = ActsInSchool::signedIn($school, $user);
    expectGatesFor($user, fn (string $permission): bool => registryAllowsAny([Role::Accountant, Role::Librarian], $permission), 'accountant+librarian');
    expect($access->roles)->toBe([Role::Accountant, Role::Librarian])
        ->and($access->staffId)->toBe($staff->id)
        ->and($access->isStaff())->toBeTrue();
    ActsInSchool::none();
});

it('gives a person with a staff role and a parent role in one school both roles, in Role case order, and the union of permissions', function (): void {
    $school = School::factory()->create();
    [$staff, $guardian] = inSchool($school, function (): array {
        $staff = Staff::factory()->create(['email' => 'staff-parent@example.com']);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Facilitator]);

        return [$staff, Guardian::factory()->withChild()->create(['email' => 'staff-parent@example.com'])];
    });
    $user = app(IdentityBinder::class)->onVerified(identifierOf('staff-parent@example.com'));

    $access = ActsInSchool::signedIn($school, $user);
    expectGatesFor($user, fn (string $permission): bool => registryAllowsAny([Role::Facilitator, Role::Parent], $permission), 'facilitator+parent');
    expect($access->roles)->toBe([Role::Facilitator, Role::Parent])
        ->and($access->staffId)->toBe($staff->id)
        ->and($access->guardianIds)->toBe([$guardian->id])
        ->and($access->isStaff())->toBeTrue()
        ->and($access->can('app.children.view'))->toBeTrue();
    ActsInSchool::none();
});

it('ignores a granted key that no manifest declares: it opens no gate and breaks no resolve', function (): void {
    $school = School::factory()->create();
    $user = ActsInSchool::userWithRole($school, Role::Facilitator);
    inSchool($school, fn (): SchoolRolePermission => SchoolRolePermission::factory()->create([
        'role_id' => app(SchoolRoles::class)->builtIn(Role::Facilitator)->id,
        'permission' => 'ghost.thing.do',
        'granted' => true,
    ]));

    $access = ActsInSchool::signedIn($school, $user);
    expect($access->roles)->toBe([Role::Facilitator])
        ->and($access->can('ghost.thing.do'))->toBeFalse()
        ->and(Gate::forUser($user)->allows('ghost.thing.do'))->toBeFalse();
    expectGatesFor($user, fn (string $permission): bool => registryAllowsAny([Role::Facilitator], $permission), 'facilitator');
    ActsInSchool::none();
});

it('keeps a built-in role with every permission taken away as staff, with every gate shut', function (): void {
    $school = School::factory()->create();
    $email = 'nothing-left@example.com';
    $user = ActsInSchool::userWithRole($school, Role::Librarian, $email);
    $staff = ActsInSchool::staffOf($school, $email);
    inSchool($school, fn (): int => SchoolRolePermission::query()
        ->where('role_id', app(SchoolRoles::class)->builtIn(Role::Librarian)->id)
        ->update(['granted' => false]));

    $access = ActsInSchool::signedIn($school, $user);
    expectGatesFor($user, fn (): bool => false, 'emptied librarian');
    expect($access->roles)->toBe([Role::Librarian])
        ->and($access->staffId)->toBe($staff->id)
        ->and($access->isStaff())->toBeTrue()
        ->and($access->hasAnyRole())->toBeTrue();
    ActsInSchool::none();
});

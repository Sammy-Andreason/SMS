<?php

declare(strict_types=1);

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Audit\Models\PlatformAuditEvent;
use App\Platform\Authorization\BuiltInRoles;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Owner\Actions\CreateSchool;
use App\Platform\Owner\Contracts\FirstAdminCreator;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\EverySchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolSwitchInTransaction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;

/**
 * The school's built-in roles as [built_in key => granted keys], sorted by key.
 *
 * @return array<string, list<string>>
 */
function builtInGrantsOf(School $school): array
{
    return inSchool($school, function (): array {
        $grants = [];
        foreach (SchoolRole::query()->whereNotNull('built_in')->get() as $role) {
            $grants[$role->built_in->value ?? ''] = $role->grantedKeys();
        }
        ksort($grants);

        return $grants;
    });
}

/** @return array<string, list<string>> the registry's grants for the five built-in roles, sorted by key */
function registryBuiltInGrants(): array
{
    $map = app(PermissionRegistry::class)->map();
    $grants = [];
    foreach (Role::staff() as $role) {
        $grants[$role->value] = $map[$role->value];
    }
    ksort($grants);

    return $grants;
}

it('seeds the five built-in roles with exactly the registry\'s permissions for each', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    foreach (Role::staff() as $role) {
        expect(app(SchoolRoles::class)->builtIn($role)->grantedKeys())->toBe(app(PermissionRegistry::class)->map()[$role->value]);
    }
    expect(SchoolRole::query()->count())->toBe(5)
        ->and(SchoolRolePermission::query()->where('granted', false)->count())->toBe(0);
});

it('names the built-in roles as the role labels do', function (): void {
    ActsInSchool::as(School::factory()->create());

    $names = app(SchoolRoles::class)->all()->map(fn (SchoolRole $role): array => [$role->built_in?->value, $role->name, $role->description])->all();

    expect($names)->toBe([
        ['school_admin', 'School admin', null],
        ['principal', 'Principal', null],
        ['accountant', 'Accountant', null],
        ['facilitator', 'Facilitator', null],
        ['librarian', 'Librarian', null],
    ]);
    foreach (Role::staff() as $role) {
        expect(app(SchoolRoles::class)->builtIn($role)->name)->toBe(__('role.'.$role->value));
    }
});

it('lists the built-in roles in the staff roles\' order, then the school\'s own by name', function (): void {
    ActsInSchool::as(School::factory()->create());
    SchoolRole::factory()->create(['name' => 'Website editor']);
    SchoolRole::factory()->create(['name' => 'Bursar']);

    expect(app(SchoolRoles::class)->all()->pluck('name')->all())
        ->toBe(['School admin', 'Principal', 'Accountant', 'Facilitator', 'Librarian', 'Bursar', 'Website editor']);
});

it('refuses a built-in role the school does not have', function (): void {
    ActsInSchool::as(School::factory()->createQuietly());

    expect(fn () => app(SchoolRoles::class)->builtIn(Role::Principal))->toThrow(LogicException::class);
});

it('seeds a school made by CreateSchool before its first admin is saved', function (): void {
    $spy = new class implements FirstAdminCreator
    {
        public ?int $rolesSeen = null;

        public ?int $grantsSeen = null;

        public function create(string $name, ?string $email, ?string $phone): void
        {
            $this->rolesSeen = SchoolRole::query()->count();
            $this->grantsSeen = SchoolRolePermission::query()->where('granted', true)->count();
        }
    };
    app()->instance(FirstAdminCreator::class, $spy);
    Auth::guard('web')->setUser(platformOwner());

    $school = app(CreateSchool::class)->handle('Hill School', 'hill-school', 'Asia/Thimphu', 'Pema', 'pema@example.com', null);

    $expectedGrants = array_sum(array_map(count(...), registryBuiltInGrants()));
    expect($spy->rolesSeen)->toBe(5)
        ->and($spy->grantsSeen)->toBe($expectedGrants)
        ->and(builtInGrantsOf($school))->toBe(registryBuiltInGrants());
});

it('seeds a school made quietly when the migration\'s seedEverySchool runs, and leaves a seeded school alone', function (): void {
    $quiet = School::factory()->createQuietly();
    $seeded = School::factory()->create();
    $seededIds = inSchool($seeded, fn (): array => SchoolRole::query()->orderBy('id')->pluck('id')->all());
    expect(inSchool($quiet, fn (): int => SchoolRole::query()->count()))->toBe(0);

    expect(app(BuiltInRoles::class)->seedEverySchool())->toBe(1);

    expect(builtInGrantsOf($quiet))->toBe(registryBuiltInGrants())
        ->and(inSchool($seeded, fn (): array => SchoolRole::query()->orderBy('id')->pluck('id')->all()))->toBe($seededIds)
        ->and(builtInGrantsOf($seeded))->toBe(registryBuiltInGrants())
        ->and(app(BuiltInRoles::class)->seedEverySchool())->toBe(0)
        ->and(inSchool($quiet, fn (): int => SchoolRole::query()->count()))->toBe(5)
        ->and(inSchool($quiet, fn (): int => SchoolRolePermission::query()->count()))->toBe(array_sum(array_map(count(...), registryBuiltInGrants())));
});

it('adds only the built-in roles a school is missing, leaving the others and their permissions alone', function (): void {
    $school = School::factory()->createQuietly();
    ActsInSchool::as($school);
    $principal = SchoolRole::factory()->builtIn(Role::Principal)->create(['name' => 'Head']);
    SchoolRolePermission::factory()->create(['role_id' => $principal->id, 'permission' => 'school.structure.view', 'granted' => false]);

    app(BuiltInRoles::class)->seed();

    $grants = builtInGrantsOf($school);
    expect(SchoolRole::query()->count())->toBe(5)
        ->and($principal->refresh()->name)->toBe('Head')
        ->and($grants['principal'])->toBe([])
        ->and($principal->permissions()->count())->toBe(1)
        ->and(array_diff_key($grants, ['principal' => true]))->toBe(array_diff_key(registryBuiltInGrants(), ['principal' => true]));
});

it('seeds an inactive school too', function (): void {
    $inactive = School::factory()->createQuietly(['is_active' => false]);

    expect(app(BuiltInRoles::class)->seedEverySchool())->toBe(1)
        ->and(builtInGrantsOf($inactive))->toBe(registryBuiltInGrants());
});

it('writes no audit events while seeding', function (): void {
    $platformBefore = PlatformAuditEvent::query()->count();
    $listened = School::factory()->create();
    $quiet = School::factory()->createQuietly();
    app(BuiltInRoles::class)->seedEverySchool();

    expect(inSchool($listened, fn (): int => AuditEvent::query()->count()))->toBe(0)
        ->and(inSchool($quiet, fn (): int => AuditEvent::query()->count()))->toBe(0)
        ->and(inSchool($quiet, fn (): int => SchoolRole::query()->count()))->toBe(5)
        ->and(PlatformAuditEvent::query()->count())->toBe($platformBefore);
});

it('stops EverySchool at the first school that throws, rolls that school back and lets the error out', function (): void {
    $first = School::factory()->createQuietly(['slug' => 'zz-every-1']);
    $broken = School::factory()->createQuietly(['slug' => 'zz-every-2']);
    $later = School::factory()->createQuietly(['slug' => 'zz-every-3']);
    $ran = [];

    // A full closure, not fn: an arrow function would capture $ran by value.
    $run = function () use ($broken, &$ran): int {
        return EverySchool::each(function (School $school) use ($broken, &$ran): void {
            $ran[] = $school->slug;
            // A write in the school, then a failure: the school's transaction is rolled back.
            SchoolRole::factory()->create(['name' => 'Made in '.$school->slug]);
            expect(app(CurrentSchool::class)->id())->toBe($school->id);
            if ($school->is($broken)) {
                throw new RuntimeException('broken school');
            }
        });
    };

    expect($run)->toThrow(RuntimeException::class, 'broken school');
    $ours = array_values(array_filter($ran, fn (string $slug): bool => str_starts_with($slug, 'zz-every-')));
    expect($ours)->toBe(['zz-every-1', 'zz-every-2'])
        ->and(inSchool($first, fn (): int => SchoolRole::query()->count()))->toBe(1)
        ->and(inSchool($broken, fn (): int => SchoolRole::query()->count()))->toBe(0)
        ->and(inSchool($later, fn (): int => SchoolRole::query()->count()))->toBe(0)
        ->and(app(CurrentSchool::class)->get())->toBeNull();
});

it('counts every school EverySchool ran, active or not, in slug order', function (): void {
    School::factory()->createQuietly(['slug' => 'zz-count-b', 'is_active' => false]);
    School::factory()->createQuietly(['slug' => 'zz-count-a']);
    $seen = [];

    $count = EverySchool::each(function (School $school) use (&$seen): void {
        $seen[] = $school->slug;
    });

    expect($count)->toBe(School::query()->count())
        ->and(array_values(array_filter($seen, fn (string $slug): bool => str_starts_with($slug, 'zz-count-'))))->toBe(['zz-count-a', 'zz-count-b']);
});

it('refuses to run EverySchool inside a transaction', function (): void {
    expect(fn () => DB::transaction(fn () => EverySchool::each(fn (School $school) => null)))
        ->toThrow(SchoolSwitchInTransaction::class);
});

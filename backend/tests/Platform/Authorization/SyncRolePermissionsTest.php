<?php

declare(strict_types=1);

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Authorization\SyncRolePermissions;
use App\Platform\Authorization\SyncRolesAfterMigrating;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\Artisan;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

/** A later release's module: one permission, granted to the principal. */
const SR_WEBSITE_MANIFEST = [
    'key' => 'website',
    'tier' => 'feature',
    'permissions' => ['website.manage' => 'website.manage'],
    'roleGrants' => ['principal' => ['website.manage']],
    'provider' => GoodServiceProvider::class,
];

/** The fifth Fees approve permission a later release adds to the together set. */
const SR_FIFTH = 'fees.extra.approve';

/**
 * Binds $manifests as the application's modules and drops what was built from the old list, as Fixtures::bindManifests
 * does, without syncing: the test runs the sync itself.
 *
 * @param  list<ModuleManifest>  $manifests
 */
function srBind(array $manifests): void
{
    app()->instance(ModuleList::class, new ModuleList($manifests));
    foreach ([PermissionRegistry::class, RoleRules::class] as $built) {
        app()->forgetInstance($built);
    }
}

/** The real modules plus a website module granting website.manage to the principal. */
function srBindWebsite(): void
{
    srBind([...ModuleRegistry::all(), ModuleManifest::fromArray(SR_WEBSITE_MANIFEST)]);
}

/**
 * The real modules with module $key's manifest changed by $change, as a later release would ship it.
 *
 * @param  Closure(array<mixed>): array<mixed>  $change
 */
function srBindChanged(string $key, Closure $change): void
{
    $manifests = [];
    foreach (ModuleRegistry::all() as $manifest) {
        if ($manifest->key === $key) {
            $data = require $manifest->path.'/module.php';
            $manifest = ModuleManifest::fromArray($change(is_array($data) ? $data : []), $manifest->path);
        }
        $manifests[] = $manifest;
    }
    srBind($manifests);
}

/** Fees with a fifth approve permission in the together set, granted to the principal as the other four are. */
function srBindFifthFeesApprove(): void
{
    srBindChanged('fees', function (array $data): array {
        /** @var array{permissions: array<string, string>, roleGrants: array<string, list<string>>, roleRules: array{together: list<array{permissions: list<string>}>}} $data */
        $data['permissions'][SR_FIFTH] = SR_FIFTH;
        $data['roleGrants']['principal'][] = SR_FIFTH;
        $data['roleRules']['together'][0]['permissions'][] = SR_FIFTH;

        return $data;
    });
}

function srSync(): int
{
    return app(SyncRolePermissions::class)->syncEverySchool();
}

/** The current school's $role row for $permission, or null. */
function srRow(SchoolRole $role, string $permission): ?SchoolRolePermission
{
    return $role->permissions()->where('permission', $permission)->first();
}

function srBuiltIn(Role $role): SchoolRole
{
    return app(SchoolRoles::class)->builtIn($role);
}

/**
 * A custom role holding exactly normalise($ticks).
 *
 * @param  list<string>  $ticks
 */
function srCustom(string $name, array $ticks): SchoolRole
{
    $role = SchoolRole::factory()->create(['name' => $name]);
    foreach (app(RoleRules::class)->normalise($role, $ticks) as $permission) {
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => $permission, 'granted' => true]);
    }

    return $role;
}

it('grants a newly declared permission to the built-in roles its manifest names, in every school, inactive ones too', function (): void {
    $active = School::factory()->create();
    $inactive = School::factory()->create(['is_active' => false]);
    srBindWebsite();

    expect(srSync())->toBe(2);

    foreach ([$active, $inactive] as $school) {
        inSchool($school, function (): void {
            expect(srBuiltIn(Role::Principal)->grantedKeys())->toContain('website.manage')
                ->and(srBuiltIn(Role::Facilitator)->grantedKeys())->not->toContain('website.manage');
            foreach (Role::staff() as $role) {
                expect(srBuiltIn($role)->grantedKeys())->toBe(app(PermissionRegistry::class)->map()[$role->value]);
            }
        });
    }
});

it('never grants it again to a role the school took it from', function (): void {
    $school = School::factory()->create();
    srBindWebsite();
    expect(srSync())->toBe(1);
    inSchool($school, fn () => srRow(srBuiltIn(Role::Principal), 'website.manage')?->update(['granted' => false]));

    expect(srSync())->toBe(0)
        ->and(inSchool($school, fn (): ?bool => srRow(srBuiltIn(Role::Principal), 'website.manage')?->granted))->toBeFalse();
});

it('gives a custom role no tick', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    $custom = srCustom('Website editor', ['school.structure.view', 'payables.bill.approve']);
    $before = $custom->grantedKeys();
    expect($before)->toBe(['approvals.view', 'payables.bill.approve', 'platform.files.download', 'school.structure.view']);
    srBindWebsite();

    $granted = app(SyncRolePermissions::class)->syncCurrentSchool();

    expect($granted)->toBe([['role' => srBuiltIn(Role::Principal)->id, 'permission' => 'website.manage']])
        ->and($custom->grantedKeys())->toBe($before);
});

it('is idempotent: a second run changes nothing and records no event', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    // A custom role missing its rule-given keys (made by hand): the first run gives them back.
    $custom = SchoolRole::factory()->create(['name' => 'Bursar']);
    SchoolRolePermission::factory()->create(['role_id' => $custom->id, 'permission' => 'payables.bill.approve', 'granted' => true]);
    srBindWebsite();

    expect(srSync())->toBe(1)
        ->and($custom->grantedKeys())->toBe(['approvals.view', 'payables.bill.approve', 'platform.files.download']);
    $events = AuditEvent::query()->count();
    $rows = SchoolRolePermission::query()->orderBy('id')->get(['id', 'role_id', 'permission', 'granted'])->toArray();

    expect(srSync())->toBe(0)
        ->and(app(SyncRolePermissions::class)->syncCurrentSchool())->toBe([])
        ->and(AuditEvent::query()->count())->toBe($events)
        ->and(SchoolRolePermission::query()->orderBy('id')->get(['id', 'role_id', 'permission', 'granted'])->toArray())->toBe($rows);
});

it('changes nothing in a school that holds today\'s defaults', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    srCustom('Website editor', ['school.structure.view', 'fees.concession.approve']);
    $events = AuditEvent::query()->count();

    expect(srSync())->toBe(0)
        ->and(AuditEvent::query()->count())->toBe($events);
});

it('re-derives approvals.view when the synced permission is an approval queue\'s', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    expect(srBuiltIn(Role::Librarian)->grantedKeys())->not->toContain('approvals.view');
    // A false approvals.view row too, as a save left it while the role decided nothing: the sync sets it true.
    SchoolRolePermission::factory()->create(['role_id' => srBuiltIn(Role::Librarian)->id, 'permission' => 'approvals.view', 'granted' => false]);
    srBindChanged('payables', function (array $data): array {
        /** @var array{roleGrants: array<string, list<string>>} $data */
        $data['roleGrants']['librarian'] = ['payables.bill.approve'];

        return $data;
    });

    expect(srSync())->toBe(1)
        ->and(srBuiltIn(Role::Librarian)->grantedKeys())->toContain('payables.bill.approve', 'approvals.view')
        ->and(srBuiltIn(Role::Facilitator)->grantedKeys())->not->toContain('approvals.view');
});

it('grants a locked key stored false on the school admin role again', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    $admin = srBuiltIn(Role::SchoolAdmin);
    srRow($admin, PermissionRegistry::ROLES_MANAGE)?->update(['granted' => false]);
    srRow($admin, 'people.staff.manage')?->update(['granted' => false]);

    expect(srSync())->toBe(1)
        ->and(srRow($admin, PermissionRegistry::ROLES_MANAGE)?->granted)->toBeTrue()
        ->and(srRow($admin, 'people.staff.manage')?->granted)->toBeTrue();
});

it('stores a new member of a tied set false where the school unticked the set', function (): void {
    $kept = School::factory()->create(['slug' => 'zz-sync-kept']);
    $unticked = School::factory()->create(['slug' => 'zz-sync-unticked']);
    inSchool($unticked, function (): void {
        foreach (['fees.concession.approve', 'fees.cancellation.approve', 'fees.writeoff.approve', 'fees.refund.approve'] as $permission) {
            srRow(srBuiltIn(Role::Principal), $permission)?->update(['granted' => false]);
        }
    });
    srBindFifthFeesApprove();

    expect(srSync())->toBe(1);

    expect(inSchool($kept, fn (): ?bool => srRow(srBuiltIn(Role::Principal), SR_FIFTH)?->granted))->toBeTrue()
        ->and(inSchool($unticked, fn (): ?bool => srRow(srBuiltIn(Role::Principal), SR_FIFTH)?->granted))->toBeFalse()
        ->and(srSync())->toBe(0);
});

it('grants a new member of a tied set to every role holding the set\'s first permission, custom included (R20)', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    $holder = srCustom('Bursar', ['fees.concession.approve']);
    $other = srCustom('Website editor', ['school.structure.view']);
    // The accountant, ticked the set beyond its defaults.
    $accountant = srBuiltIn(Role::Accountant);
    foreach (['fees.concession.approve', 'fees.cancellation.approve', 'fees.writeoff.approve', 'fees.refund.approve', 'approvals.view'] as $permission) {
        SchoolRolePermission::factory()->create(['role_id' => $accountant->id, 'permission' => $permission, 'granted' => true]);
    }
    $otherBefore = $other->grantedKeys();
    srBindFifthFeesApprove();

    srSync();

    $rules = app(RoleRules::class);
    expect($holder->grantedKeys())->toContain(SR_FIFTH)
        ->and($accountant->grantedKeys())->toContain(SR_FIFTH)
        ->and(srBuiltIn(Role::Principal)->grantedKeys())->toContain(SR_FIFTH)
        ->and($other->grantedKeys())->toBe($otherBefore)
        // The set is held whole, so the form ticks it and a later save keeps it.
        ->and($rules->ticksOf($holder))->toContain('fees.concession.approve')
        ->and($rules->normalise($holder, $rules->ticksOf($holder)))->toBe($holder->grantedKeys());
});

it('follows the set\'s first permission where a member was split from it by hand (R16)', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    srRow(srBuiltIn(Role::Principal), 'fees.refund.approve')?->update(['granted' => false]);

    expect(srSync())->toBe(1)
        ->and(srRow(srBuiltIn(Role::Principal), 'fees.refund.approve')?->granted)->toBeTrue();
});

it('runs after migrations go up, also when none were pending, and not after a rollback or a pretend run', function (): void {
    $school = School::factory()->create();
    srBindWebsite();
    $listener = app(SyncRolesAfterMigrating::class);
    $principalHolds = fn (): bool => inSchool($school, fn (): bool => in_array('website.manage', srBuiltIn(Role::Principal)->grantedKeys(), true));

    $listener->handle(new MigrationsEnded('down'));
    $listener->handle(new MigrationsEnded('up', ['pretend' => true]));
    $listener->handle(new NoPendingMigrations('down'));
    expect($principalHolds())->toBeFalse();

    $listener->handle(new MigrationsEnded('up'));
    expect($principalHolds())->toBeTrue();

    inSchool($school, fn () => srRow(srBuiltIn(Role::Principal), 'website.manage')?->delete());
    $listener->handle(new NoPendingMigrations('up'));
    expect($principalHolds())->toBeTrue();
});

it('is wired to the migration events', function (): void {
    $school = School::factory()->create();
    srBindWebsite();

    event(new NoPendingMigrations('up'));

    expect(inSchool($school, fn (): array => srBuiltIn(Role::Principal)->grantedKeys()))->toContain('website.manage');
});

it('audits each school it changed as platform.school_role.permissions_synced with the permissions granted', function (): void {
    $changed = School::factory()->create();
    $untouched = School::factory()->create();
    inSchool($untouched, fn () => srRow(srBuiltIn(Role::Principal), 'fees.status.view')?->update(['granted' => false]));
    srBindWebsite();
    inSchool($untouched, fn () => SchoolRolePermission::factory()->create(['role_id' => srBuiltIn(Role::Principal)->id, 'permission' => 'website.manage', 'granted' => false]));

    expect(srSync())->toBe(1);

    $synced = fn (School $school): array => inSchool($school, fn (): array => AuditEvent::query()->where('action', 'platform.school_role.permissions_synced')->get()->all());
    expect($synced($untouched))->toBe([]);
    $events = $synced($changed);
    expect($events)->toHaveCount(1);
    $principal = inSchool($changed, fn (): string => srBuiltIn(Role::Principal)->id);
    expect($events[0]->after)->toBe(['granted' => [['role' => $principal, 'permission' => 'website.manage']]])
        ->and($events[0]->subject_type)->toBeNull();
    // Each row it wrote is audited by the model.
    expect(inSchool($changed, fn (): int => AuditEvent::query()->where('action', 'platform.school_role_permission.created')->count()))->toBe(1);
});

it('seeds a school\'s missing built-in roles first', function (): void {
    $quiet = School::factory()->createQuietly();

    srSync();

    expect(inSchool($quiet, fn (): int => SchoolRole::query()->whereNotNull('built_in')->count()))->toBe(5);
});

it('syncs every school from roles:sync and prints how many changed', function (): void {
    School::factory()->create();
    srBindWebsite();

    expect(Artisan::call('roles:sync'))->toBe(0)
        ->and(Artisan::output())->toContain(__('console.roles_synced', ['count' => 1]));
});

it('gives a school made before the fixtures are enabled the fixture module\'s grants', function (): void {
    $school = School::factory()->create();

    Fixtures::enable();

    expect(inSchool($school, fn (): array => srBuiltIn(Role::Principal)->grantedKeys()))->toContain('fixture.things.view')
        ->and(inSchool($school, fn (): array => srBuiltIn(Role::SchoolAdmin)->grantedKeys()))->toContain('fixture.things.view', 'fixture.things.create');
});

afterEach(function (): void {
    Fixtures::disable();
});

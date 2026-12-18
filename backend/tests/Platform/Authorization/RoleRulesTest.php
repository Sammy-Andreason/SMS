<?php

declare(strict_types=1);

use App\Platform\Approvals\Contracts\ApprovalQueue;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Tenancy\Models\School;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;
use Tests\Support\ActsInSchool;

/** A built-in role of $role, not saved (the rules read only whether it is built in, and which). */
function rrBuiltIn(Role $role): SchoolRole
{
    return SchoolRole::factory()->builtIn($role)->make();
}

/** A custom role, not saved. */
function rrCustom(): SchoolRole
{
    return SchoolRole::factory()->make(['name' => 'Website editor']);
}

/** @return list<string> every tick offered on $role, over every group */
function rrOffered(SchoolRole $role): array
{
    return array_merge(...array_values(app(RoleRules::class)->offered($role)));
}

it('changes nothing when applied to today\'s defaults', function (): void {
    ActsInSchool::as(School::factory()->create());

    foreach (Role::staff() as $role) {
        $builtIn = app(SchoolRoles::class)->builtIn($role);
        expect($builtIn->grantedKeys())->toBe(app(PermissionRegistry::class)->map()[$role->value])
            ->and(app(RoleRules::class)->normalise($builtIn, $builtIn->grantedKeys()))->toBe($builtIn->grantedKeys(), "{$role->value} changed")
            // And the form shows exactly the ticks that give them back.
            ->and(app(RoleRules::class)->normalise($builtIn, app(RoleRules::class)->ticksOf($builtIn)))->toBe($builtIn->grantedKeys(), "{$role->value} ticks do not give back its grants")
            // No built-in role holds both sides of a money control today.
            ->and(app(RoleRules::class)->moneyPairsHeld($builtIn->grantedKeys()))->toBe([], "{$role->value} holds a money pair");
    }
});

it('locks school.roles.manage, people.staff.view and people.staff.manage on the built-in school admin only', function (): void {
    $rules = app(RoleRules::class);
    $keeps = ['people.staff.manage', 'people.staff.view', 'school.roles.manage'];

    expect($rules->locked(rrBuiltIn(Role::SchoolAdmin)))->toBe($keeps);
    foreach ([Role::Principal, Role::Accountant, Role::Facilitator, Role::Librarian] as $role) {
        expect($rules->locked(rrBuiltIn($role)))->toBe([], "{$role->value} has locked ticks");
    }
    expect($rules->locked(rrCustom()))->toBe([]);

    // A crafted save that leaves them out gets them back on the school admin.
    $admin = $rules->normalise(rrBuiltIn(Role::SchoolAdmin), []);
    expect($admin)->toContain(...$keeps);

    // Elsewhere they are ordinary ticks (staff ones) or not offered (roles), never added.
    expect($rules->normalise(rrBuiltIn(Role::Principal), []))->not->toContain(...$keeps)
        ->and($rules->normalise(rrCustom(), []))->toBe(['leave.request.create', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'staff.attendance.check_in']);
});

it('offers school.roles.manage on the school admin role and on no other', function (): void {
    $rules = app(RoleRules::class);

    expect(rrOffered(rrBuiltIn(Role::SchoolAdmin)))->toContain('school.roles.manage');
    foreach ([Role::Principal, Role::Accountant, Role::Facilitator, Role::Librarian] as $role) {
        expect(rrOffered(rrBuiltIn($role)))->not->toContain('school.roles.manage');
        // A crafted tick is dropped.
        expect($rules->normalise(rrBuiltIn($role), ['school.roles.manage']))->not->toContain('school.roles.manage');
    }
    expect(rrOffered(rrCustom()))->not->toContain('school.roles.manage')
        ->and($rules->normalise(rrCustom(), ['school.roles.manage', 'people.staff.manage']))->toBe(['leave.request.create', 'people.staff.manage', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'staff.attendance.check_in']);
});

it('never offers app.children.view, app.student.self, approvals.view, fees.reminder.schedule or platform.files.download', function (): void {
    // Every staff role's five (never ticks) and the family apps' permissions (S50) are never offered either.
    $never = [
        'app.children.view', 'app.student.self', 'approvals.view', 'fees.reminder.schedule', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'leave.request.create', 'staff.attendance.check_in',
        'child_leave.request', 'attendance.reports.view_child', 'attendance.reports.view_self', 'discipline.note.view_child', 'discipline.note.view_self',
        'fees.child.view', 'fees.claim.create',
    ];
    $rules = app(RoleRules::class);

    foreach ([...array_map(rrBuiltIn(...), Role::staff()), rrCustom()] as $role) {
        expect(rrOffered($role))->not->toContain(...$never);
        // Ticked anyway: the app ones are dropped; the rest follow their rules, not the tick.
        expect($rules->normalise($role, ['app.children.view', 'app.student.self', 'approvals.view', 'fees.reminder.schedule']))
            ->not->toContain('app.children.view', 'app.student.self', 'approvals.view', 'fees.reminder.schedule');
    }

    // Every staff role holds the file download, ticked or not.
    expect($rules->normalise(rrCustom(), []))->toBe(['leave.request.create', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'staff.attendance.check_in']);

    // fees.reminder.schedule follows fees.reminder.manage or settings.money.manage.
    expect($rules->normalise(rrCustom(), ['fees.reminder.manage']))->toContain('fees.reminder.schedule')
        ->and($rules->normalise(rrCustom(), ['settings.money.manage']))->toContain('fees.reminder.schedule')
        ->and($rules->normalise(rrCustom(), ['fees.status.view']))->not->toContain('fees.reminder.schedule');

    // Every other permission is offered somewhere: school.roles.manage on the school admin, the rest on every role.
    $offered = rrOffered(rrBuiltIn(Role::SchoolAdmin));
    $tiedOff = ['fees.cancellation.approve', 'fees.writeoff.approve', 'fees.refund.approve', 'fees.deposit.approve'];
    expect(array_values(array_diff(array_keys(app(PermissionRegistry::class)->permissions()), $offered)))
        ->toEqualCanonicalizing([...$never, ...$tiedOff])
        ->and(array_values(array_diff($offered, rrOffered(rrCustom()))))->toBe(['school.roles.manage']);
});

it('grants approvals.view exactly when the role can decide an approval queue', function (): void {
    $rules = app(RoleRules::class);
    $queuePermissions = [];
    foreach (app(ModuleList::class)->all as $manifest) {
        foreach ($manifest->approvals as $class) {
            $queue = app($class);
            $queuePermissions[] = $queue instanceof ApprovalQueue ? $queue->permission() : throw new LogicException("{$class} is no ApprovalQueue");
        }
    }
    // Payables has two: the principal's and, above the principal's limit, the director's (pilot plan B1.3); Fees has
    // four, the deposit releases the fourth (pilot plan B2.4b); the leave requests are the ninth (Stage 2 part 2 L5).
    expect($queuePermissions)->toHaveCount(9);

    foreach ($queuePermissions as $permission) {
        // The tick that holds it: a Fees approve permission is ticked as the set (its first key).
        $tick = str_starts_with($permission, 'fees.') && str_ends_with($permission, '.approve') ? 'fees.concession.approve' : $permission;
        $granted = $rules->normalise(rrCustom(), [$tick]);
        expect($granted)->toContain($permission)->toContain('approvals.view');
    }

    foreach (rrOffered(rrBuiltIn(Role::SchoolAdmin)) as $tick) {
        $granted = $rules->normalise(rrBuiltIn(Role::SchoolAdmin), [$tick]);
        $decides = array_intersect($queuePermissions, $granted) !== [];
        expect(in_array('approvals.view', $granted, true))->toBe($decides, "ticking {$tick}");
    }
});

it('ticks the four Fees approve permissions together', function (): void {
    $rules = app(RoleRules::class);
    $set = ['fees.cancellation.approve', 'fees.concession.approve', 'fees.refund.approve', 'fees.writeoff.approve'];

    $fees = $rules->offered(rrCustom())['fees'];
    expect($fees)->toContain('fees.concession.approve');
    expect($fees)->not->toContain('fees.cancellation.approve', 'fees.writeoff.approve', 'fees.refund.approve');

    // The first one speaks for the set (R16): ticked, all four are granted.
    $granted = $rules->normalise(rrCustom(), ['fees.concession.approve']);
    expect(array_values(array_intersect($granted, $set)))->toBe($set);

    // A member ticked on its own is not a tick: nothing of the set is granted.
    expect(array_intersect($rules->normalise(rrCustom(), ['fees.refund.approve', 'fees.writeoff.approve']), $set))->toBe([]);
});

it('names every permission a tick stands for, a together set whole, and nothing that is not a tick (R29)', function (): void {
    $rules = app(RoleRules::class);
    $custom = $rules->tickPermissions(rrCustom());
    $admin = $rules->tickPermissions(rrBuiltIn(Role::SchoolAdmin));

    // The offered ticks, each in offered() order, with the Fees approvals set expanded in place after its first key.
    $expected = [];
    foreach (rrOffered(rrCustom()) as $tick) {
        $expected = [...$expected, ...($tick === 'fees.concession.approve' ? ['fees.concession.approve', 'fees.cancellation.approve', 'fees.writeoff.approve', 'fees.refund.approve', 'fees.deposit.approve'] : [$tick])];
    }

    expect($custom)->toBe($expected)
        ->and($custom)->not->toContain('approvals.view', 'fees.reminder.schedule', 'platform.files.download', 'app.children.view', PermissionRegistry::ROLES_MANAGE)
        ->and($admin)->toContain(PermissionRegistry::ROLES_MANAGE)
        ->and(array_values(array_diff($admin, [PermissionRegistry::ROLES_MANAGE])))->toBe($custom);
});

it('reads the form\'s ticks from what a role holds', function (): void {
    ActsInSchool::as(School::factory()->create());
    $rules = app(RoleRules::class);
    $principal = app(SchoolRoles::class)->builtIn(Role::Principal);

    $ticks = $rules->ticksOf($principal);
    expect($ticks)->toContain('fees.concession.approve', 'settings.money.manage');
    expect($ticks)->not->toContain('fees.refund.approve', 'approvals.view', 'fees.reminder.schedule', 'platform.files.download');

    // Part of a set held (one row taken off by hand): the set is not ticked.
    $row = $principal->permissions()->where('permission', 'fees.refund.approve')->firstOrFail();
    $row->forceFill(['granted' => false])->save();
    expect($rules->ticksOf($principal))->not->toContain('fees.concession.approve')
        ->and($rules->ticksOf(rrCustom()))->toBe([]);
});

it('groups the ticks by module, Platform first, each in a module that declares them', function (): void {
    $offered = app(RoleRules::class)->offered(rrBuiltIn(Role::SchoolAdmin));
    $modules = app(ModuleList::class);

    expect(array_key_first($offered))->toBe('platform');
    $order = array_map(fn (ModuleManifest $manifest): string => $manifest->key, $modules->all);
    expect(array_slice(array_keys($offered), 1))->toBe(array_values(array_intersect($order, array_keys($offered))));

    foreach ($offered as $group => $keys) {
        $declared = $group === 'platform' ? PermissionRegistry::PLATFORM_PERMISSIONS : ($modules->manifest($group)->permissions ?? []);
        expect($keys)->not->toBe([]);
        foreach ($keys as $key) {
            expect($declared)->toHaveKey($key);
        }
    }

    expect($offered['platform'])->toContain('school.roles.manage', 'settings.money.manage')
        ->and($offered['people'])->toContain('people.staff.manage')
        ->and($offered['ledger'])->toContain('ledger.journal.post');
});

it('refuses a manifest whose roleRules name another module\'s permission', function (): void {
    $manifest = fn (array $rules): ModuleManifest => ModuleManifest::fromArray([
        'key' => 'probe', 'tier' => 'feature', 'permissions' => ['probe.a.make' => 'x', 'probe.a.approve' => 'y'],
        'roleGrants' => [], 'provider' => GoodServiceProvider::class, 'roleRules' => $rules,
    ]);

    // Its own, and a Platform source or approver: accepted.
    $good = $manifest([
        'adminKeeps' => ['probe.a.make'],
        'together' => [['permissions' => ['probe.a.make', 'probe.a.approve'], 'labelKey' => 'probe.both']],
        'derived' => ['probe.a.approve' => ['probe.a.make', 'settings.money.manage']],
        'moneyControls' => [['probe.a.make', 'probe.a.approve'], ['probe.a.make', 'settings.money.manage']],
    ]);
    expect($good->roleRules['moneyControls'])->toBe([['probe.a.make', 'probe.a.approve'], ['probe.a.make', 'settings.money.manage']])
        ->and($manifest([])->roleRules)->toBe(['adminKeeps' => [], 'together' => [], 'derived' => [], 'moneyControls' => []]);

    foreach ([
        ['adminKeeps' => ['fees.payment.record']],
        ['adminKeeps' => ['school.roles.manage']],
        ['together' => [['permissions' => ['probe.a.make', 'fees.refund.approve'], 'labelKey' => 'x']]],
        ['together' => [['permissions' => ['probe.a.make'], 'labelKey' => 'x']]],
        ['together' => [['permissions' => ['probe.a.make', 'probe.a.approve']]]],
        ['derived' => ['fees.reminder.schedule' => ['probe.a.make']]],
        ['derived' => ['probe.a.approve' => ['fees.reminder.manage']]],
        ['derived' => ['probe.a.approve' => []]],
        ['moneyControls' => [['fees.payment.record', 'probe.a.approve']]],
        ['moneyControls' => [['probe.a.make', 'fees.payment.void']]],
        ['moneyControls' => [['settings.money.manage', 'probe.a.approve']]],
        ['moneyControls' => [['probe.a.make', 'probe.a.make']]],
        ['moneyControls' => [['probe.a.make']]],
        ['notARule' => []],
    ] as $bad) {
        expect(fn () => $manifest($bad))->toThrow(InvalidArgumentException::class);
    }
});

/**
 * RoleRules over the real modules plus a probe module with $roleRules, built straight from the constructor, so a rule
 * the manifest reader would refuse still reaches RoleRules' own checks.
 *
 * @param  array{adminKeeps?: list<string>, together?: list<array{permissions: list<string>, labelKey: string}>, derived?: array<string, list<string>>, moneyControls?: list<array{0: string, 1: string}>}  $roleRules  missing kinds have none
 * @param  list<class-string<ApprovalQueue>>  $approvals
 */
function rrRulesWith(array $roleRules, array $approvals = []): RoleRules
{
    $probe = new ModuleManifest(
        key: 'probe', tier: 'feature', dependsOn: [],
        permissions: ['probe.a.make' => 'x', 'probe.a.approve' => 'y', 'probe.a.view' => 'z', 'probe.a.check' => 'w'],
        roleGrants: [], nav: [], provider: GoodServiceProvider::class, approvals: $approvals, roleRules: [...ModuleManifest::NO_ROLE_RULES, ...$roleRules],
    );
    $modules = new ModuleList([...ModuleRegistry::all(), $probe]);

    return new RoleRules($modules, new PermissionRegistry($modules));
}

it('refuses rules that would make the form and the stored grants disagree', function (Closure $rules, string $message): void {
    // offered() reads the derived keys, so a clash found on first use is found here too.
    $offered = fn (): array => ($built = $rules()) instanceof RoleRules ? $built->offered(rrCustom()) : throw new LogicException('The dataset builds no RoleRules.');
    expect($offered)->toThrow(LogicException::class, $message);
})->with([
    'a permission in two together sets' => [fn (): RoleRules => rrRulesWith(['together' => [
        ['permissions' => ['probe.a.make', 'probe.a.approve'], 'labelKey' => 'x'],
        ['permissions' => ['probe.a.view', 'probe.a.approve'], 'labelKey' => 'y'],
    ]]), 'Permission [probe.a.approve] is in two together sets.'],
    'a set first in one set and a member of another' => [fn (): RoleRules => rrRulesWith(['together' => [
        ['permissions' => ['probe.a.make', 'probe.a.approve'], 'labelKey' => 'x'],
        ['permissions' => ['probe.a.view', 'probe.a.make'], 'labelKey' => 'y'],
    ]]), 'Permission [probe.a.make] is in two together sets.'],
    'a derived key following a derived key' => [fn (): RoleRules => rrRulesWith(['derived' => ['probe.a.view' => ['probe.a.check'], 'probe.a.check' => ['probe.a.make']]]), 'Derived permission [probe.a.view] follows [probe.a.check], itself derived.'],
    'a derived key following approvals.view' => [fn (): RoleRules => rrRulesWith(['derived' => ['probe.a.view' => ['approvals.view']]]), 'Derived permission [probe.a.view] follows [approvals.view], itself derived.'],
    'an unknown approver' => [fn (): RoleRules => rrRulesWith(['moneyControls' => [['probe.a.make', 'probe.nothing.approve']]]), 'Money control [probe.a.make, probe.nothing.approve] names an unknown permission.'],
    'a derived key in a together set' => [fn (): RoleRules => rrRulesWith([
        'together' => [['permissions' => ['probe.a.make', 'probe.a.approve'], 'labelKey' => 'x']],
        'derived' => ['probe.a.approve' => ['probe.a.view']],
    ]), 'Derived permission [probe.a.approve] is also ticked'],
    'a derived key that leads a together set' => [fn (): RoleRules => rrRulesWith([
        'together' => [['permissions' => ['probe.a.make', 'probe.a.approve'], 'labelKey' => 'x']],
        'derived' => ['probe.a.make' => ['probe.a.view']],
    ]), 'Derived permission [probe.a.make] is also ticked'],
    'a derived key the school admin keeps' => [fn (): RoleRules => rrRulesWith(['adminKeeps' => ['probe.a.view'], 'derived' => ['probe.a.view' => ['probe.a.make']]]), 'Derived permission [probe.a.view] is also ticked'],
    'a derived key every staff role holds' => [fn (): RoleRules => rrRulesWith(['derived' => ['platform.files.download' => ['probe.a.make']]]), 'Derived permission [platform.files.download] is also ticked'],
    'a derived key never offered' => [fn (): RoleRules => rrRulesWith(['derived' => ['app.children.view' => ['probe.a.make']]]), 'Derived permission [app.children.view] is also ticked'],
]);

it('refuses an approval queue whose permission is itself derived', function (): void {
    $queue = new class implements ApprovalQueue
    {
        public function key(): string
        {
            return 'probe';
        }

        public function label(): string
        {
            return 'probe';
        }

        public function permission(): string
        {
            return 'probe.a.view';
        }

        public function count(): int
        {
            return 0;
        }

        public function url(): string
        {
            return '/';
        }
    };
    app()->instance($queue::class, $queue);

    $rules = rrRulesWith(['derived' => ['probe.a.view' => ['probe.a.make']]], [$queue::class]);

    expect(fn () => $rules->offered(rrCustom()))->toThrow(LogicException::class, 'Approval queue permission [probe.a.view] is itself derived.');
});

it('refuses a registered approval queue that is no approval queue', function (): void {
    $rules = rrRulesWith([], [stdClass::class]); // @phpstan-ignore argument.type (a crafted manifest: the class is deliberately no queue)

    expect(fn () => $rules->offered(rrCustom()))->toThrow(LogicException::class, 'is no approval queue.');
});

it('offers each group as a list, gives the ticks sorted and the money pairs held as a list', function (): void {
    ActsInSchool::as(School::factory()->create());
    $rules = app(RoleRules::class);
    $admin = app(SchoolRoles::class)->builtIn(Role::SchoolAdmin);

    foreach ($rules->offered($admin) as $group => $ticks) {
        expect(array_keys($ticks))->toBe(range(0, count($ticks) - 1), "{$group} is no list");
    }

    // Offered in group order (School settings first), given back as ticks sorted: banking comes before settings.
    $role = SchoolRole::factory()->create(['name' => 'Bursar']);
    foreach (['settings.money.manage', 'banking.account.manage'] as $key) {
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => $key]);
    }
    expect($rules->ticksOf($role))->toBe(['banking.account.manage', 'settings.money.manage']);

    // Only the last declared pair held: it comes back alone, at position 0.
    $pairs = $rules->moneyPairs();
    $last = $pairs[count($pairs) - 1];
    expect($rules->moneyPairsHeld([$last['maker'], $last['approver']]))->toBe([$last]);
});

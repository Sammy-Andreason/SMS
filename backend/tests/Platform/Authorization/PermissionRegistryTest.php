<?php

declare(strict_types=1);

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Fixtures\Modules\Good\GoodServiceProvider;

function registry(): PermissionRegistry
{
    return app(PermissionRegistry::class);
}

/** @param  list<Role>  $roles */
function contextWith(array $roles, ?User $user = null): AccessContext
{
    return new AccessContext($user->id ?? (string) Str::uuid7(), $roles, null, [], null, registry());
}

it('grants facilitator app.sections.view and denies people.staff.manage', function (): void {
    expect(registry()->allows(Role::Facilitator, 'app.sections.view'))->toBeTrue()
        ->and(registry()->allows(Role::Facilitator, 'people.staff.manage'))->toBeFalse()
        ->and(registry()->allows(Role::Facilitator, 'no.such.permission'))->toBeFalse();
});

it('maps every role exactly as Stage 1 specifies', function (): void {
    // The ledger's views go to the school admin and support too (D33); its work to the accountant, and its approvals
    // and the powers that undo something to the principal. Fees likewise (D33, design 6.1): the school admin and
    // support see fee status and reports; the accountant records and prepares; the principal approves and voids late.
    $admin = [
        // approvals.view: the school admin decides leave (Stage 2 part 2 L5, N8).
        'approvals.view', 'attendance.reports.view', 'attendance.reports.view_all', 'attendance.reports.view_own', 'attendance.review.decide', 'attendance.roll_call.any', 'attendance.settings.manage', 'banking.report.view', 'fees.reminder.schedule', 'fees.report.view', 'fees.status.view', 'leave.balance.adjust', 'leave.balance.view_all', 'leave.request.create', 'leave.request.decide', 'leave.types.manage', 'ledger.journal.view', 'ledger.report.view', 'payables.report.view', 'people.enrolment.promote', 'people.staff.manage', 'people.staff.private', 'people.staff.view', 'people.student.health.view', 'people.student.import', 'people.student.manage', 'people.student.partnership.view', 'people.student.readmit', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'platform.support.manage', 'school.calendar.manage', 'school.calendar.view', 'school.class.manage', 'school.roles.manage', 'school.section.edit_closed', 'school.structure.view', 'school.subject.manage', 'school.year.manage', 'school.year.reopen', 'settings.modules.manage', 'settings.money.manage', 'settings.school.manage', 'staff.attendance.check_in', 'staff.attendance.mark', 'staff.attendance.view', 'website.manage',
    ];

    expect(registry()->map())->toBe([
        'school_admin' => $admin,
        // The approvals inbox: exactly the holders of a queue's permission (InboxTest walks it).
        'principal' => ['approvals.view', 'attendance.month.finalise', 'attendance.period.take', 'attendance.reports.view', 'attendance.reports.view_all', 'attendance.reports.view_own', 'attendance.review.decide', 'attendance.roll_call.any', 'attendance.roll_call.take', 'attendance.settings.manage', 'attendance.sync', 'banking.report.view', 'banking.transfer.void', 'child_leave.decide', 'discipline.note.create', 'discipline.note.view_all', 'fees.cancellation.approve', 'fees.concession.approve', 'fees.deposit.approve', 'fees.payment.void', 'fees.refund.approve', 'fees.reminder.schedule', 'fees.report.view', 'fees.status.view', 'fees.writeoff.approve', 'leave.balance.view_all', 'leave.request.create', 'leave.request.decide', 'leave.types.manage', 'ledger.budget.approve', 'ledger.control.override', 'ledger.journal.view', 'ledger.period.reopen', 'ledger.report.view', 'overview.roll_call.remind', 'overview.today.view', 'payables.bill.approve', 'payables.report.view', 'people.staff.view', 'people.student.health.view', 'people.student.partnership.view', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'settings.money.manage', 'staff.attendance.check_in', 'staff.attendance.mark', 'staff.attendance.view', 'website.manage'],
        'accountant' => ['banking.account.manage', 'banking.reconcile', 'banking.report.view', 'banking.statement.import', 'banking.transfer.create', 'fees.charge.adjust', 'fees.claim.verify', 'fees.concession.manage', 'fees.deposit.record', 'fees.enrolment.manage', 'fees.payment.record', 'fees.refund.request', 'fees.reminder.manage', 'fees.reminder.schedule', 'fees.report.view', 'fees.setup.manage', 'fees.status.view', 'fees.writeoff.request', 'leave.request.create', 'ledger.budget.manage', 'ledger.journal.post', 'ledger.journal.view', 'ledger.period.close', 'ledger.report.view', 'ledger.setup.manage', 'payables.bill.manage', 'payables.bill.pay', 'payables.pettycash.spend', 'payables.report.view', 'payables.supplier.manage', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in'],
        'facilitator' => ['app.sections.view', 'attendance.period.take', 'attendance.reports.view', 'attendance.reports.view_own', 'attendance.roll_call.take', 'attendance.sync', 'child_leave.decide', 'discipline.note.create', 'leave.request.create', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in'],
        'librarian' => ['leave.request.create', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in'],
        // The school calendar is every role's to read (the apps), parents and students too (A2).
        'parent' => ['app.children.view', 'attendance.reports.view', 'attendance.reports.view_child', 'child_leave.request', 'discipline.note.view_child', 'fees.child.view', 'fees.claim.create', 'platform.inbox.view', 'school.calendar.view'],
        'student' => ['app.student.self', 'attendance.reports.view', 'attendance.reports.view_self', 'discipline.note.view_self', 'platform.inbox.view', 'school.calendar.view'],
        // Reopening a year, re-admitting a student and changing a closed year's sections are the school admin's
        // own (owner decisions O11, O14, O18). Health information and the partnership answers are not support's to
        // see (O21: the school admin and the principal). The settings are the school's own to set (§6.1, ruling R2).
        // Every staff role and support may follow a signed file link (platform.files.download).
        'support' => array_values(array_diff($admin, ['platform.support.manage', 'people.student.readmit', 'school.year.reopen', 'school.section.edit_closed', 'people.student.health.view', 'people.student.partnership.view', 'settings.modules.manage', 'settings.money.manage', 'settings.school.manage', 'fees.reminder.schedule', 'school.roles.manage', 'website.manage',
            // The part 1 table grants support none of attendance (S79).
            'attendance.reports.view', 'attendance.reports.view_all', 'attendance.reports.view_own', 'attendance.review.decide', 'attendance.roll_call.any', 'attendance.settings.manage',
            // Part 2 (T36): support sees staff days and leave types; it checks in, asks for, decides and adjusts no
            // leave, and marks no day. Staff private details are the school admin's alone (ruling T91), and so are the
            // per-type leave balances, which tell the kind of leave a person took (D38 fix round).
            'staff.attendance.check_in', 'staff.attendance.mark', 'leave.request.create', 'leave.request.decide', 'leave.balance.adjust', 'leave.balance.view_all', 'people.staff.private',
            // Deciding no queue, support has no approvals inbox (N8).
            'approvals.view'])),
    ]);

    expect(array_keys(registry()->permissions()))->toEqualCanonicalizing([
        'school.year.manage', 'school.class.manage', 'school.subject.manage', 'school.structure.view',
        'school.calendar.manage', 'school.calendar.view',
        'people.staff.view', 'people.staff.manage', 'people.student.view', 'people.student.manage',
        'people.student.import', 'people.enrolment.promote', 'platform.support.manage',
        'school.year.reopen', 'people.student.readmit', 'school.section.edit_closed', 'people.student.health.view',
        'people.student.partnership.view', 'app.children.view', 'app.sections.view', 'app.student.self',
        'settings.modules.manage', 'settings.money.manage', 'settings.school.manage', 'platform.files.download', 'approvals.view',
        'school.roles.manage',
        'ledger.setup.manage', 'ledger.journal.view', 'ledger.report.view', 'ledger.journal.post', 'ledger.control.override',
        'ledger.period.close', 'ledger.period.reopen', 'ledger.budget.manage', 'ledger.budget.approve',
        'fees.setup.manage', 'fees.enrolment.manage', 'fees.status.view', 'fees.payment.record', 'fees.payment.void',
        'fees.charge.adjust', 'fees.concession.manage', 'fees.concession.approve', 'fees.refund.request',
        'fees.writeoff.request', 'fees.refund.approve', 'fees.writeoff.approve', 'fees.cancellation.approve',
        'fees.reminder.manage', 'fees.reminder.schedule', 'fees.report.view', 'fees.deposit.record', 'fees.deposit.approve',
        'payables.supplier.manage', 'payables.bill.manage', 'payables.bill.approve', 'payables.bill.approve_high', 'payables.bill.pay', 'payables.pettycash.spend', 'payables.report.view',
        'banking.account.manage', 'banking.transfer.create', 'banking.transfer.void', 'banking.statement.import', 'banking.reconcile', 'banking.report.view',
        'website.manage',
        'platform.inbox.view', 'platform.home.view',
        'attendance.sync', 'attendance.roll_call.take', 'attendance.roll_call.any', 'attendance.period.take', 'attendance.reports.view',
        'attendance.reports.view_own', 'attendance.reports.view_all', 'attendance.reports.view_child', 'attendance.reports.view_self',
        'attendance.month.finalise', 'attendance.review.decide', 'attendance.settings.manage', 'child_leave.request', 'child_leave.decide',
        'discipline.note.create', 'discipline.note.view_all', 'discipline.note.view_child', 'discipline.note.view_self',
        'staff.attendance.check_in', 'staff.attendance.view', 'staff.attendance.mark', 'leave.request.create', 'leave.request.decide',
        'leave.types.manage', 'leave.balance.view_all', 'leave.balance.adjust', 'people.staff.private',
        'fees.child.view', 'fees.claim.create', 'fees.claim.verify', 'overview.today.view', 'overview.roll_call.remind',
    ]);
});

it('grants reopening a year, re-admitting a student and editing a closed year\'s sections to the school admin only', function (): void {
    foreach (['school.year.reopen', 'people.student.readmit', 'school.section.edit_closed'] as $permission) {
        $granted = array_values(array_filter(Role::cases(), fn (Role $role): bool => registry()->allows($role, $permission)));

        expect($granted)->toBe([Role::SchoolAdmin]);
    }
});

it('has a translation for every permission label', function (): void {
    $json = json_decode((string) file_get_contents(lang_path('en.json')), true);
    $strings = is_array($json) ? $json : [];

    $missing = array_values(array_filter(
        registry()->permissions(),
        fn (string $label): bool => ! is_string($strings[$label] ?? null) || $strings[$label] === '',
    ));

    expect(registry()->permissions())->not->toBeEmpty()
        ->and($missing)->toBe([]);
});

it('defines each permission as a Gate ability resolved against the current AccessContext', function (): void {
    $user = User::factory()->create();

    foreach (array_keys(registry()->permissions()) as $permission) {
        expect(Gate::has($permission))->toBeTrue();
    }

    // No context bound (no school request): everything is denied.
    expect(Gate::forUser($user)->allows('app.sections.view'))->toBeFalse();

    app()->instance(AccessContext::class, contextWith([Role::Facilitator], $user));
    expect(Gate::forUser($user)->allows('app.sections.view'))->toBeTrue()
        ->and(Gate::forUser($user)->allows('people.staff.manage'))->toBeFalse();

    app()->instance(AccessContext::class, contextWith([Role::Facilitator, Role::Principal], $user));
    expect(Gate::forUser($user)->allows('people.staff.view'))->toBeTrue();

    app()->instance(AccessContext::class, contextWith([], $user));
    expect(Gate::forUser($user)->allows('school.structure.view'))->toBeFalse();
});

it('answers a Gate check only for the user the AccessContext was resolved for', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    app()->instance(AccessContext::class, contextWith([Role::Facilitator], $user));

    expect(Gate::forUser($user)->allows('app.sections.view'))->toBeTrue()
        ->and(Gate::forUser($other)->allows('app.sections.view'))->toBeFalse();
});

it('refuses a grant of an undeclared permission, a non-role key and a permission declared twice', function (): void {
    $manifest = fn (array $permissions, array $grants): ModuleManifest => ModuleManifest::fromArray([
        'key' => 'probe', 'tier' => 'feature', 'permissions' => $permissions, 'roleGrants' => $grants,
        'provider' => GoodServiceProvider::class,
    ]);

    expect(fn () => new PermissionRegistry(new ModuleList([$manifest(['a.b.c' => 'x'], ['facilitator' => ['a.b.d']])])))
        ->toThrow(LogicException::class, 'a.b.d');
    expect(fn () => new PermissionRegistry(new ModuleList([$manifest(['a.b.c' => 'x'], ['headmaster' => ['a.b.c']])])))
        ->toThrow(LogicException::class, 'headmaster');
    expect(fn () => new PermissionRegistry(new ModuleList([$manifest(['a.b.c' => 'x'], []), $manifest(['a.b.c' => 'y'], [])])))
        ->toThrow(LogicException::class, 'a.b.c');
});

it('knows which roles are staff roles', function (): void {
    expect(array_map(fn (Role $role): string => $role->value, Role::staff()))
        ->toBe(['school_admin', 'principal', 'accountant', 'facilitator', 'librarian'])
        ->and(Role::Support->isStaff())->toBeFalse() // from a support grant, never a staff_roles row
        ->and(Role::Parent->isStaff())->toBeFalse()
        ->and(Role::Student->isStaff())->toBeFalse();
});

/** Stage 2 part 1's permissions with the roles each is granted to by default (plan task A3, S43). */
const PART_1_GRANTS = [
    'attendance.sync' => ['facilitator', 'principal'],
    'attendance.roll_call.take' => ['facilitator', 'principal'],
    'attendance.roll_call.any' => ['principal', 'school_admin'],
    'attendance.period.take' => ['facilitator', 'principal'],
    'attendance.reports.view' => ['facilitator', 'principal', 'school_admin', 'parent', 'student'],
    // The principal and the school admin hold it too: it opens the section reports to staff (B6, S203).
    'attendance.reports.view_own' => ['facilitator', 'principal', 'school_admin'],
    'attendance.reports.view_all' => ['principal', 'school_admin'],
    'attendance.reports.view_child' => ['parent'],
    'attendance.reports.view_self' => ['student'],
    'attendance.month.finalise' => ['principal'],
    'attendance.review.decide' => ['principal', 'school_admin'],
    'attendance.settings.manage' => ['principal', 'school_admin'],
    'child_leave.request' => ['parent'],
    'child_leave.decide' => ['facilitator', 'principal'],
    'discipline.note.create' => ['facilitator', 'principal'],
    'discipline.note.view_all' => ['principal'],
    'discipline.note.view_child' => ['parent'],
    'discipline.note.view_self' => ['student'],
];

it('declares every part 1 permission with its default grants', function (): void {
    foreach (PART_1_GRANTS as $permission => $roles) {
        expect(registry()->permissions())->toHaveKey($permission);
        foreach (Role::cases() as $role) {
            expect(registry()->allows($role, $permission))
                ->toBe(in_array($role->value, $roles, true), "{$permission} for {$role->value}");
        }
    }
});

it('gives platform.inbox.view to every staff role, a custom one included, and to parent and student', function (): void {
    expect(PermissionRegistry::INBOX_VIEW)->toBe('platform.inbox.view')
        ->and(PermissionRegistry::PLATFORM_PERMISSIONS)->toHaveKey('platform.inbox.view')
        ->and(PermissionRegistry::EVERY_STAFF_ROLE)->toContain('platform.inbox.view');

    // Never a tick: a custom role saved with nothing ticked still holds it.
    $custom = SchoolRole::factory()->make(['name' => 'Office clerk']);
    expect(app(RoleRules::class)->offeredKeys($custom))->not->toContain('platform.inbox.view')
        ->and(app(RoleRules::class)->normalise($custom, []))->toContain('platform.inbox.view');
});

it('gives platform.home.view, the school\'s home, to every staff role, a custom one included, and to support, never to parent or student, and never as a tick (pilot browser test, Blocker 1)', function (): void {
    expect(PermissionRegistry::HOME_VIEW)->toBe('platform.home.view')
        ->and(PermissionRegistry::PLATFORM_PERMISSIONS)->toHaveKey('platform.home.view')
        ->and(PermissionRegistry::EVERY_STAFF_ROLE)->toContain('platform.home.view');
    $custom = SchoolRole::factory()->make(['name' => 'Director']);
    expect(app(RoleRules::class)->offeredKeys($custom))->not->toContain('platform.home.view')
        ->and(app(RoleRules::class)->normalise($custom, []))->toContain('platform.home.view');
    foreach (Role::cases() as $role) {
        expect(registry()->allows($role, 'platform.home.view'))->toBe($role->isStaff() || $role === Role::Support, $role->value);
    }
});

it('answers platform.inbox.view for each built-in role from the registry itself', function (): void {
    foreach (Role::cases() as $role) {
        expect(registry()->allows($role, 'platform.inbox.view'))->toBeTrue("{$role->value} lacks the inbox")
            ->and(registry()->map()[$role->value])->toContain('platform.inbox.view');
    }
});

it('never offers the parent and student permissions on a staff role', function (): void {
    $familyOnly = ['child_leave.request', 'attendance.reports.view_child', 'attendance.reports.view_self', 'discipline.note.view_child', 'discipline.note.view_self'];

    expect(PermissionRegistry::NOT_OFFERED)->toContain(...$familyOnly);

    $roles = [SchoolRole::factory()->make(['name' => 'Office clerk']), ...array_map(fn (Role $role): SchoolRole => SchoolRole::factory()->builtIn($role)->make(), Role::staff())];
    foreach ($roles as $role) {
        $offered = app(RoleRules::class)->offeredKeys($role);
        expect(array_intersect($familyOnly, $offered))->toBe([])
            ->and(app(RoleRules::class)->normalise($role, $familyOnly))->not->toContain(...$familyOnly);
    }
});

it('gives school.calendar.view to every staff role, never as a tick (S78)', function (): void {
    $custom = SchoolRole::factory()->make(['name' => 'Office clerk']);

    expect(PermissionRegistry::EVERY_STAFF_ROLE)->toContain('school.calendar.view')
        ->and(app(RoleRules::class)->offeredKeys($custom))->not->toContain('school.calendar.view')
        ->and(app(RoleRules::class)->normalise($custom, []))->toContain('school.calendar.view');
    foreach (Role::cases() as $role) {
        expect(registry()->allows($role, 'school.calendar.view'))->toBeTrue("{$role->value} lacks the calendar");
    }
});

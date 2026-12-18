<?php

declare(strict_types=1);

use App\Modules\Leave\LeavePermission;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Authorization\SyncRolePermissions;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\SettingDefinitions;
use App\Platform\Settings\Settings;
use App\Platform\Settings\SettingType;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Route;
use Tests\Support\ActsInSchool;

/** Part 2's permissions with the built-in roles each is granted to by default (plan task P1, T36, N10). */
const PART_2_GRANTS = [
    'staff.attendance.check_in' => ['school_admin', 'principal', 'accountant', 'facilitator', 'librarian'],
    'staff.attendance.view' => ['principal', 'school_admin', 'support'],
    'staff.attendance.mark' => ['principal', 'school_admin'],
    'leave.request.create' => ['school_admin', 'principal', 'accountant', 'facilitator', 'librarian'],
    'leave.request.decide' => ['principal', 'school_admin'],
    'leave.types.manage' => ['principal', 'school_admin', 'support'],
    // Not support's: a balance per type tells who took maternity or medical leave (owner decision D38, fix round).
    'leave.balance.view_all' => ['principal', 'school_admin'],
    'leave.balance.adjust' => ['school_admin'],
    // Ruling T91: the school admin's alone; a support grant does not read private staff details.
    'people.staff.private' => ['school_admin'],
];

/** @return array<array-key, mixed> lang/en.json */
function leaveStrings(): array
{
    $json = json_decode((string) file_get_contents(lang_path('en.json')), true);

    return is_array($json) ? $json : [];
}

it('declares every part 2 permission with its default grants', function (): void {
    $registry = app(PermissionRegistry::class);

    expect(LeavePermission::CHECK_IN)->toBe('staff.attendance.check_in')
        ->and(LeavePermission::ATTENDANCE_VIEW)->toBe('staff.attendance.view')
        ->and(LeavePermission::ATTENDANCE_MARK)->toBe('staff.attendance.mark')
        ->and(LeavePermission::REQUEST_CREATE)->toBe('leave.request.create')
        ->and(LeavePermission::REQUEST_DECIDE)->toBe('leave.request.decide')
        ->and(LeavePermission::TYPES_MANAGE)->toBe('leave.types.manage')
        ->and(LeavePermission::BALANCE_VIEW_ALL)->toBe('leave.balance.view_all')
        ->and(LeavePermission::BALANCE_ADJUST)->toBe('leave.balance.adjust');

    // Leave's eight in its manifest; the staff record's private part in People's.
    expect(array_keys(app(ModuleList::class)->manifest('leave')->permissions ?? []))->toEqualCanonicalizing(array_slice(array_keys(PART_2_GRANTS), 0, 8))
        ->and(app(ModuleList::class)->manifest('people')->permissions ?? [])->toHaveKey('people.staff.private');

    foreach (PART_2_GRANTS as $permission => $roles) {
        expect($registry->permissions())->toHaveKey($permission);
        foreach (Role::cases() as $role) {
            expect($registry->allows($role, $permission))
                ->toBe(in_array($role->value, $roles, true), "{$permission} for {$role->value}");
        }
    }
});

it('gives check-in and asking for leave to every staff role, a custom one included, and never as a tick', function (): void {
    $both = [LeavePermission::CHECK_IN, LeavePermission::REQUEST_CREATE];
    expect(PermissionRegistry::EVERY_STAFF_ROLE)->toContain(...$both);

    // Never a tick, on a custom role or a built-in one; a custom role saved with nothing ticked holds both.
    $custom = SchoolRole::factory()->make(['name' => 'Cook']);
    $roles = [$custom, ...array_map(fn (Role $role): SchoolRole => SchoolRole::factory()->builtIn($role)->make(), Role::staff())];
    foreach ($roles as $role) {
        expect(array_intersect($both, app(RoleRules::class)->offeredKeys($role)))->toBe([])
            ->and(app(RoleRules::class)->normalise($role, []))->toContain(...$both);
    }

    // Review Focus 3: a cook whose only role is a custom one, made before this release (no rows for the two), is given
    // both by the roles sync and may then check in and ask for leave.
    $school = School::factory()->create();
    inSchool($school, function (): void {
        $cook = SchoolRole::factory()->create(['name' => 'Cook']);
        $staff = Staff::factory()->create(['email' => 'cook@example.com']);
        StaffRole::factory()->forRole($cook)->create(['staff_id' => $staff->id]);
    });
    app(SyncRolePermissions::class)->syncEverySchool();
    $user = app(IdentityBinder::class)->onVerified(Identifier::parse('cook@example.com') ?? throw new LogicException('not an email'));

    $access = ActsInSchool::signedIn($school, $user);
    expect($access->can(LeavePermission::CHECK_IN))->toBeTrue()
        ->and($access->can(LeavePermission::REQUEST_CREATE))->toBeTrue()
        ->and($access->can(LeavePermission::REQUEST_DECIDE))->toBeFalse()
        ->and($access->can(LeavePermission::ATTENDANCE_VIEW))->toBeFalse();
    ActsInSchool::none();
});

it('registers the four notification types with their channels', function (): void {
    $modules = app(ModuleList::class);

    expect($modules->manifest('leave')->notifications ?? [])->toBe([
        'leave.request_submitted' => ['channels' => ['inbox', 'push']],
        'leave.request_decided' => ['channels' => ['inbox', 'push', 'email']],
    ])
        ->and($modules->manifest('people')->notifications ?? [])->toBe([
            'people.staff_contract_ending' => ['channels' => ['inbox', 'push']],
            'people.staff_probation_ending' => ['channels' => ['inbox', 'push']],
        ]);
});

it('declares leave.year_start_month with default 1 and refuses 0 and 13', function (): void {
    $month = app(SettingDefinitions::class)->get('leave.year_start_month');

    expect($month->type)->toBe(SettingType::Int)
        ->and($month->permissions)->toBe([LeavePermission::TYPES_MANAGE])
        ->and($month->nullable)->toBeFalse()
        ->and($month->accepts(1))->toBeTrue()->and($month->accepts(12))->toBeTrue()
        ->and($month->accepts(0))->toBeFalse()->and($month->accepts(13))->toBeFalse();

    inSchool(School::factory()->create(), function (): void {
        expect(app(Settings::class)->int('leave.year_start_month'))->toBe(1);
    });
});

it('labels every new permission, problem code, type and setting in lang/en.json', function (): void {
    $strings = leaveStrings();
    $labelled = fn (string $key): bool => is_string($strings[$key] ?? null) && $strings[$key] !== '' && $strings[$key] !== $key;

    foreach (array_keys(PART_2_GRANTS) as $permission) {
        expect($labelled(app(PermissionRegistry::class)->permissions()[$permission]))->toBeTrue("no label for {$permission}");
    }

    $codes = [
        'leave.not_staff', 'leave.type_unavailable', 'leave.request.dates_reversed', 'leave.request.no_school_day',
        'leave.request.outside_leave_year', 'leave.request.year_not_open', 'leave.request.too_long', 'leave.request.half_day_single_day',
        'leave.request.overlaps', 'leave.request.over_balance', 'leave.request.not_waiting', 'leave.request.not_yours_to_decide',
        'staff_attendance.not_a_school_day', 'staff_attendance.already_marked',
    ];
    expect(ProblemCodes::ALL)->toContain(...$codes);
    foreach ($codes as $code) {
        expect($labelled($code))->toBeTrue("no detail for {$code}");
    }
    // The two details the plan gives word for word (L4).
    expect($strings['leave.request.dates_reversed'])->toBe('The last day is before the first day.')
        ->and($strings['leave.request.no_school_day'])->toBe('These dates fall on a weekend, a holiday or a break you do not work. They are not counted as leave.');

    expect($labelled('settings.leave.label.leave.year_start_month'))->toBeTrue()
        ->and($strings['settings.roles.group.leave'] ?? null)->toBe('Staff leave and attendance');

    // Each notice's title and body (L4, L5, P5), as __() fills them; the email subject names nobody (S14).
    $notices = [
        'leave.notice.request_submitted.title' => 'Leave request',
        'leave.notice.request_submitted.body' => ':name asked for :days of :type, :range.',
        'leave.notice.request_decided.approved.title' => 'Leave approved',
        'leave.notice.request_decided.approved.body' => ':Type for :range (:days) was approved by :decider.',
        'leave.notice.request_decided.rejected.title' => 'Leave not approved',
        'leave.notice.request_decided.rejected.body' => ':Type for :range (:days) was not approved by :decider.',
        'leave.notice.request_decided.rejected.unchanged' => ' Your :type balance is unchanged.',
        'leave.notice.request_decided.rejected.lapsed' => ' Its leave year has closed, so these days have lapsed.',
        'leave.notice.request_decided.note' => ' Note: :note',
        'leave.notice.request_decided.subject' => 'Your leave request was decided',
        'people.notice.staff_contract_ending.title' => 'Contract ends soon: :name',
        'people.notice.staff_contract_ending.body' => ":name's contract ends on :date, :when. Ask the office to renew it or record the change.",
        'people.notice.staff_probation_ending.title' => 'Probation ends soon: :name',
        'people.notice.staff_probation_ending.body' => ":name's probation ends on :date, :when.",
    ];
    foreach ($notices as $key => $text) {
        expect($strings[$key] ?? null)->toBe($text, "{$key}");
    }
    expect(__('leave.notice.request_decided.rejected.body', ['type' => 'casual leave', 'range' => '3 to 5 March', 'days' => '3 days', 'decider' => 'Dorji']))
        ->toBe('Casual leave for 3 to 5 March (3 days) was not approved by Dorji.');
});

it('passes the architecture rules: leave depends on school and people only', function (): void {
    $leave = app(ModuleList::class)->manifest('leave');

    expect($leave?->dependsOn)->toBe(['school', 'people']);

    // Leave's Routes hold no route yet; none it later adds runs the module switch.
    $switched = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $runsModule = array_filter($route->gatherMiddleware(), fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'module:'));
        if ($route->getMetadata('module') === 'leave' && $runsModule !== []) {
            $switched[] = $route->uri();
        }
    }
    expect($switched)->toBe([]);
});

it('declares leave as a feature module with no switch, always on', function (): void {
    $modules = app(ModuleList::class);
    $leave = $modules->manifest('leave');

    expect($leave)->toBeInstanceOf(ModuleManifest::class)
        ->and($leave?->tier)->toBe(ModuleManifest::TIER_FEATURE)
        ->and($leave?->isSwitchable())->toBeFalse();

    inSchool(School::factory()->create(), function (): void {
        expect(app(SchoolModules::class)->isOn('leave'))->toBeTrue();
    });
    $switchable = array_map(fn (ModuleManifest $manifest): string => $manifest->key, $modules->switchable());
    expect($switchable)->not->toContain('leave');

    // The core tier is still exactly People and School (T48).
    $core = array_values(array_map(fn (ModuleManifest $m): string => $m->key, array_filter($modules->all, fn (ModuleManifest $m): bool => $m->tier === ModuleManifest::TIER_CORE)));
    sort($core);
    expect($core)->toBe(['people', 'school']);
});

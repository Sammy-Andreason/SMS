<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\Actions\RestoreLeaveType;
use App\Modules\Leave\Actions\SaveLeaveType;
use App\Modules\Leave\Actions\SaveLeaveYearStart;
use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Livewire\Types\Form;
use App\Modules\Leave\Livewire\Types\Index;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\StartingLeaveTypes;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

beforeEach(function (): void {
    // Leave year 2027 (the default January start).
    Carbon::setTestNow('2027-03-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A type's fields: Study leave, paid, school days, 6 days from 2027, no carry-forward, unless others are given.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function leaveTypeData(array $data = []): array
{
    return [
        'name' => 'Study leave', 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => '6',
        'carries_forward' => false, 'carry_forward_cap' => null, 'effective_year' => 2027, ...$data,
    ];
}

/** @param  array<string, mixed>  $data */
function saveLeaveType(array $data = [], ?LeaveType $type = null): LeaveType
{
    return app(SaveLeaveType::class)->handle($type, leaveTypeData($data));
}

/** @return list<array{string, string|null, bool, string, float, bool, float|null, int}> each type's name, key, paid, counting and this year's policy, in order */
function leaveTypeRows(): array
{
    return array_values(LeaveType::query()->orderBy('position')->get()->map(function (LeaveType $type): array {
        $policy = app(LeavePolicies::class)->for($type, 2027);

        return $policy === null
            ? [$type->name, $type->system_key?->value, $type->is_paid, $type->counting->value, -1.0, false, null, 0]
            : [$type->name, $type->system_key?->value, $type->is_paid, $type->counting->value, $policy->yearly_days, $policy->carries_forward, $policy->carry_forward_cap, $policy->effective_year];
    })->all());
}

it('seeds the five starting types with their yearly days when the Leave types screen first opens, and only once', function (): void {
    [$a, $b] = twoSchools();
    ActsInSchool::setupAdmin($a);

    Livewire::test(Index::class)->assertOk()
        ->assertSee('Casual leave')->assertSee('Maternity leave')->assertSee('Calendar days')->assertSee('Up to 90 days');

    $starting = [
        ['Casual leave', 'casual', true, 'school_days', 10.0, false, null, 2027],
        ['Medical leave', 'medical', true, 'school_days', 10.0, false, null, 2027],
        ['Earned leave', 'earned', true, 'school_days', 12.0, true, 90.0, 2027],
        ['Paternity leave', 'paternity', true, 'school_days', 10.0, false, null, 2027],
        ['Maternity leave', 'maternity', true, 'calendar_days', 180.0, false, null, 2027],
    ];
    expect(leaveTypeRows())->toBe($starting)
        ->and(LeavePolicyVersion::query()->count())->toBe(5)
        ->and(array_map(fn (LeaveSystemKey $key): string => $key->value, LeaveSystemKey::cases()))->toBe(['casual', 'medical', 'earned', 'paternity', 'maternity']);

    // Opened again, and once every type is archived: nothing more (archived types count as the school's own).
    Livewire::test(Index::class)->assertOk();
    LeaveType::query()->get()->each(fn (LeaveType $type): LeaveType => app(ArchiveLeaveType::class)->handle($type));
    // Archived types are under the filter, not in the list as it opens.
    Livewire::test(Index::class)->assertOk()->assertDontSee('Casual leave')
        ->set('filterValues.status', 'archived')->assertSee('Casual leave')->assertSee('Maternity leave');
    expect(app(StartingLeaveTypes::class)->seedIfNone())->toBeFalse()
        ->and(LeaveType::query()->count())->toBe(5)
        ->and(LeavePolicyVersion::query()->count())->toBe(5);

    // The other school has none until its own screen opens.
    expect(inSchool($b, fn (): int => LeaveType::query()->count()))->toBe(0);
});

it('creates no leave type when a school is created', function (): void {
    // T50: no School::created hook; only the screen, Grant now and the daily job seed.
    $school = School::factory()->create();

    expect(inSchool($school, fn (): int => LeaveType::query()->count()))->toBe(0)
        ->and(inSchool($school, fn (): int => LeavePolicyVersion::query()->count()))->toBe(0);
});

it('seeds once when two callers seed at the same moment, the second answering false', function (): void {
    $school = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        app(CurrentSchool::class)->set($school);

        // The other caller has inserted the first starting type (the very row the seeder writes) and holds its
        // transaction; this seeder's check cannot see it yet, so its insert waits on the indexes and then loses.
        $holder = RaceHolder::start('leave_seed_race_holder', <<<'PHP'
            $pdo->prepare("insert into leave_types (id, school_id, name, system_key, is_paid, counting, position, created_at, updated_at) values (?, ?, 'Casual leave', 'casual', true, 'school_days', 1, now(), now())")->execute([$c['id'], $c['school']]);
            echo 'seeding';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);

        $started = microtime(true);
        $seeded = app(StartingLeaveTypes::class)->seedIfNone();
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('seeding')
            ->and($seeded)->toBeFalse()
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(LeaveType::query()->pluck('name')->all())->toBe(['Casual leave'])
            ->and(LeavePolicyVersion::query()->count())->toBe(0)
            // Asked again, it sees the other caller's type.
            ->and(app(StartingLeaveTypes::class)->seedIfNone())->toBeFalse();
    } finally {
        RaceConnection::close($school, function (): void {
            LeavePolicyVersion::query()->get()->each(fn (LeavePolicyVersion $version): ?bool => $version->delete());
            LeaveType::query()->get()->each(fn (LeaveType $type): ?bool => $type->delete());
        });
    }
});

it('refuses a duplicate name in words, ignoring case, and allows it at another school', function (): void {
    [$a, $b] = twoSchools();
    ActsInSchool::setupAdmin($a);

    // Added from the form.
    Livewire::test(Form::class)
        ->set('name', ' Study leave ')->set('isPaid', false)->set('counting', 'calendar_days')->set('yearlyDays', '2.5')
        ->call('save')->assertRedirect(route('leave.types', ['school' => $a]));
    $study = LeaveType::query()->sole();
    expect($study->name)->toBe('Study leave')
        ->and($study->name_key)->toBe('study leave')
        ->and($study->is_paid)->toBeFalse()
        ->and($study->counting)->toBe(LeaveCounting::CalendarDays)
        ->and($study->system_key)->toBeNull()
        ->and(app(LeavePolicies::class)->for($study, 2027)?->yearly_days)->toBe(2.5);

    expect(refusedWith(fn () => saveLeaveType(['name' => 'study LEAVE'])))->toBe('name|leave.type.name_taken')
        ->and(refusedWith(fn () => saveLeaveType(['name' => '  '])))->toBe('name|leave.type.name_required')
        ->and(refusedWith(fn () => saveLeaveType(['name' => str_repeat('a', 61)])))->toBe('name|leave.type.name_required')
        ->and(refusedWith(fn () => saveLeaveType(['counting' => 'hours'])))->toBe('counting|leave.type.counting_invalid');
    Livewire::test(Form::class)->set('name', 'STUDY leave')->set('yearlyDays', '3')->call('save')
        ->assertHasErrors(['name' => __('leave.type.name_taken')]);

    // Its own name, saved again, is no clash; renamed, the old name is free.
    saveLeaveType(['name' => 'Study Leave'], $study);
    expect($study->fresh()?->name)->toBe('Study Leave');

    ActsInSchool::setupAdmin($b);
    expect(saveLeaveType()->name)->toBe('Study leave')
        ->and(LeaveType::query()->count())->toBe(1);
});

it('changes this year\'s days while unused and refuses once the year was opened, offering next year', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $policies = app(LeavePolicies::class);

    $type = saveLeaveType(['yearly_days' => 10]);
    $version = LeavePolicyVersion::query()->sole();

    // Unused: the same version is changed.
    saveLeaveType(['yearly_days' => '12', 'carries_forward' => true, 'carry_forward_cap' => '30'], $type);
    expect(LeavePolicyVersion::query()->sole()->id)->toBe($version->id)
        ->and($policies->for($type, 2027)?->yearly_days)->toBe(12.0)
        ->and($policies->for($type, 2027)?->carries_forward)->toBeTrue()
        ->and($policies->for($type, 2027)?->carry_forward_cap)->toBe(30.0);

    // L2 opens the year: the version is used and frozen, and the year has an opening (ruling T113).
    $version->refresh()->forceFill(['used_at' => now()])->save();
    LeaveYearOpening::factory()->create(['leave_type_id' => $type->id, 'leave_year' => 2027, 'policy_version_id' => $version->id]);

    expect(refusedWith(fn () => saveLeaveType(['yearly_days' => '14', 'carries_forward' => true, 'carry_forward_cap' => '30'], $type)))->toBe('effective_year|leave.policy.year_opened')
        ->and(__('leave.policy.year_opened'))->toBe('This year\'s leave was already granted. Change it from next year, or adjust each person\'s balance.')
        // A rename that leaves this year's policy as it is, is no change to it.
        ->and(saveLeaveType(['name' => 'Study days', 'yearly_days' => '12', 'carries_forward' => true, 'carry_forward_cap' => '30'], $type)->name)->toBe('Study days');

    // Next year: a new version; this year keeps its own.
    saveLeaveType(['yearly_days' => '14', 'effective_year' => 2028], $type);
    expect($policies->for($type, 2027)?->yearly_days)->toBe(12.0)
        ->and($policies->for($type, 2028)?->yearly_days)->toBe(14.0)
        ->and($policies->for($type, 2028)?->carries_forward)->toBeFalse()
        ->and(LeavePolicyVersion::query()->count())->toBe(2);

    // Only the current leave year or the next.
    expect(refusedWith(fn () => saveLeaveType(['effective_year' => 2029], $type)))->toBe('effective_year|leave.policy.year_invalid')
        ->and(refusedWith(fn () => saveLeaveType(['effective_year' => 2026], $type)))->toBe('effective_year|leave.policy.year_invalid')
        ->and(refusedWith(fn () => saveLeaveType(['effective_year' => 'next'], $type)))->toBe('effective_year|leave.policy.year_invalid');

    // The form offers next year once this year is opened, and says so.
    Livewire::test(Form::class, ['type' => $type])->assertSet('effectiveYear', '2028')->assertSet('yearlyDays', '14')
        ->assertSee(__('leave.policy.this_year_opened'));

    // A version used by an earlier year's opening: 2027 is not opened, so the form and the Action both leave it open
    // (ruling T113: opened means a 2027 opening of the type, whatever version it used).
    $carried = LeaveType::factory()->create();
    $used = LeavePolicyVersion::factory()->create(['leave_type_id' => $carried->id, 'effective_year' => 2026, 'yearly_days' => 4]);
    $used->forceFill(['used_at' => now()])->save();
    LeaveYearOpening::factory()->create(['leave_type_id' => $carried->id, 'leave_year' => 2026, 'policy_version_id' => $used->id]);
    Livewire::test(Form::class, ['type' => $carried])->assertSet('effectiveYear', '2027')->assertSet('yearlyDays', '4')
        ->assertDontSee(__('leave.policy.this_year_opened'));
    expect($policies->isOpened($carried, 2026))->toBeTrue()
        ->and($policies->isOpened($carried, 2027))->toBeFalse()
        ->and($policies->for(saveLeaveType(['name' => 'Carried', 'yearly_days' => '5'], $carried), 2027)?->yearly_days)->toBe(5.0);
});

it('reads the version in force for a year, the latest at or before it', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $type = LeaveType::factory()->create();
    foreach ([2025 => 5.0, 2027 => 7.5, 2029 => 9.0] as $year => $days) {
        LeavePolicyVersion::factory()->create(['leave_type_id' => $type->id, 'effective_year' => $year, 'yearly_days' => $days]);
    }
    $other = LeaveType::factory()->create();
    LeavePolicyVersion::factory()->create(['leave_type_id' => $other->id, 'effective_year' => 2024, 'yearly_days' => 1]);

    $policies = app(LeavePolicies::class);
    $days = fn (int $year): ?float => $policies->for($type, $year)?->yearly_days;

    expect($days(2024))->toBeNull()
        ->and($days(2025))->toBe(5.0)
        ->and($days(2026))->toBe(5.0)
        ->and($days(2027))->toBe(7.5)
        ->and($days(2028))->toBe(7.5)
        ->and($days(2029))->toBe(9.0)
        ->and($days(2040))->toBe(9.0)
        ->and($policies->for($other, 2030)?->yearly_days)->toBe(1.0);
});

it('refuses a cap without carry-forward and days that are not a multiple of 0.5', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    foreach (['2.3', '367', '-1', 'ten', '', '1e1', 2.25, null] as $days) {
        expect(refusedWith(fn () => saveLeaveType(['yearly_days' => $days])))->toBe('yearly_days|leave.policy.days_invalid');
    }
    foreach (['2.3', '-0.5', '400', 'lots'] as $cap) {
        expect(refusedWith(fn () => saveLeaveType(['carries_forward' => true, 'carry_forward_cap' => $cap])))->toBe('carry_forward_cap|leave.policy.cap_invalid');
    }
    expect(refusedWith(fn () => saveLeaveType(['carries_forward' => false, 'carry_forward_cap' => '5'])))->toBe('carry_forward_cap|leave.policy.cap_without_carry')
        ->and(LeaveType::query()->count())->toBe(0);

    // The edges that pass: none, a whole year, a half day, a cap of 0, no cap.
    expect(app(LeavePolicies::class)->for(saveLeaveType(['name' => 'A', 'yearly_days' => '0']), 2027)?->yearly_days)->toBe(0.0)
        ->and(app(LeavePolicies::class)->for(saveLeaveType(['name' => 'B', 'yearly_days' => 366]), 2027)?->yearly_days)->toBe(366.0)
        ->and(app(LeavePolicies::class)->for(saveLeaveType(['name' => 'C', 'yearly_days' => ' 0.5 ']), 2027)?->yearly_days)->toBe(0.5)
        ->and(app(LeavePolicies::class)->for(saveLeaveType(['name' => 'D', 'carries_forward' => true, 'carry_forward_cap' => '0']), 2027)?->carry_forward_cap)->toBe(0.0)
        ->and(app(LeavePolicies::class)->for(saveLeaveType(['name' => 'E', 'carries_forward' => true, 'carry_forward_cap' => '']), 2027)?->carry_forward_cap)->toBeNull();

    // The database refuses them too.
    $type = LeaveType::query()->where('name', 'A')->sole();
    expectViolation(fn () => LeavePolicyVersion::factory()->create(['leave_type_id' => $type->id, 'effective_year' => 2030, 'yearly_days' => 2.3]), 'leave_policy_versions_days');
    expectViolation(fn () => LeavePolicyVersion::factory()->create(['leave_type_id' => $type->id, 'effective_year' => 2030, 'carries_forward' => false, 'carry_forward_cap' => 5]), 'leave_policy_versions_cap_needs_carry');
});

it('archives and restores a type, audited', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $type = saveLeaveType();

    app(ArchiveLeaveType::class)->handle($type, 'No longer given');
    expect($type->fresh()?->archived_at)->not->toBeNull();
    $archivedAt = $type->fresh()?->archived_at;

    // Archiving again keeps the first date.
    Carbon::setTestNow('2027-03-20 10:00:00');
    app(ArchiveLeaveType::class)->handle($type);
    expect($type->fresh()?->archived_at)->toEqual($archivedAt);

    app(RestoreLeaveType::class)->handle($type, 'Given again');
    expect($type->fresh()?->archived_at)->toBeNull();

    expect(array_map(fn (AuditEvent $event): string => $event->action.' '.$event->reason, array_values(array_filter(auditTrail($type->id), fn (AuditEvent $event): bool => $event->action !== 'leave.type.created'))))
        ->toBe(['leave.type.archived No longer given', 'leave.type.restored Given again']);

    // Each needs leave.types.manage.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Accountant));
    expect(fn () => app(ArchiveLeaveType::class)->handle($type))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RestoreLeaveType::class)->handle($type))->toThrow(AuthorizationException::class)
        ->and(fn () => saveLeaveType(['name' => 'Other']))->toThrow(AuthorizationException::class);
});

it('saves the leave year start month and refuses one outside 1 to 12', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $settings = app(Settings::class);

    expect($settings->int('leave.year_start_month'))->toBe(1);

    app(SaveLeaveYearStart::class)->handle(7);
    expect($settings->fresh('leave.year_start_month')->int('leave.year_start_month'))->toBe(7)
        // The current leave year follows it: 15 March 2027 is in the year that started in July 2026.
        ->and(app(LeavePolicies::class)->currentYear())->toBe(2026);

    foreach ([0, 13, -1] as $month) {
        expect(refusedWith(fn () => app(SaveLeaveYearStart::class)->handle($month)))->toBe('year_start_month|leave.year_start.invalid');
    }

    // From the screen.
    $page = Livewire::test(Index::class)->assertSet('yearStartMonth', '7')->set('yearStartMonth', '4')->call('saveYearStart');
    $page->assertHasNoErrors();
    $page->set('yearStartMonth', '13')->call('saveYearStart');
    $page->assertHasErrors(['yearStartMonth' => __('leave.year_start.invalid')]);
    expect($settings->fresh('leave.year_start_month')->int('leave.year_start_month'))->toBe(4);

    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Facilitator));
    expect(fn () => app(SaveLeaveYearStart::class)->handle(1))->toThrow(AuthorizationException::class);
});

it('refuses the screen to a facilitator', function (): void {
    [$a] = twoSchools();
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    ActsInSchool::signedIn($a, $facilitator);
    // The list is kept to its holders by its route (below); opened without leave.types.manage, it seeds nothing.
    Livewire::test(Index::class);
    expect(LeaveType::query()->count())->toBe(0);
    $type = LeaveType::factory()->create();
    Livewire::test(Form::class)->assertForbidden();
    Livewire::test(Form::class, ['type' => $type])->assertForbidden();

    // Opened by the admin, then sent by the facilitator: refused on the request, nothing saved.
    ActsInSchool::signedIn($a, $admin);
    $page = Livewire::test(Index::class)->assertOk()->set('yearStartMonth', '9');
    $form = Livewire::test(Form::class, ['type' => $type])->assertOk()->set('name', 'Renamed');
    ActsInSchool::signedIn($a, $facilitator);
    $page->call('saveYearStart')->assertForbidden();
    $form->call('save')->assertForbidden();

    expect(app(Settings::class)->fresh('leave.year_start_month')->int('leave.year_start_month'))->toBe(1)
        ->and($type->fresh()?->name)->not->toBe('Renamed');

    // The route too; the screen is not in the facilitator's navigation.
    ActsInSchool::none();
    http()->actingAs($facilitator);
    http()->get(route('leave.types', ['school' => $a]))->assertForbidden();
    http()->actingAs($admin);
    http()->get(route('leave.types', ['school' => $a]))->assertOk()->assertSee(__('leave.nav.types'));
});

it('refuses a policy from a form drawn before the leave year start moved, so it never lands a year off (Phase L rm1, T212)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $study = saveLeaveType();

    // March 2027, a January start: the form is drawn on "this year", 2027. Then the start moves to July, so this year
    // is 2026-27 and 2027 is next year; the form's 2027 would now be next year's policy.
    $form = Livewire::test(Form::class, ['type' => $study])->assertSet('effectiveYear', '2027')->set('yearlyDays', '12');
    app(SaveLeaveYearStart::class)->handle(7);
    $form->call('save')->assertHasErrors(['effectiveYear' => __('leave.policy.year_start_changed')]);
    $form->assertNoRedirect();
    expect(LeavePolicyVersion::query()->where('leave_type_id', $study->id)->pluck('yearly_days', 'effective_year')->all())->toBe([2026 => 6.0]);

    // Drawn again, it saves this year's policy.
    Livewire::test(Form::class, ['type' => $study])->assertSet('effectiveYear', '2026')->set('yearlyDays', '12')->call('save')->assertHasNoErrors();
    expect(app(LeavePolicies::class)->for($study, 2026)?->yearly_days)->toBe(12.0);

    // The Action itself: a start month other than the one held now is refused; the one held is saved.
    expect(refusedWith(fn () => saveLeaveType(['name' => 'Exam leave', 'effective_year' => 2026, 'start_month' => 1])))->toBe('effective_year|leave.policy.year_start_changed')
        ->and(refusedWith(fn () => saveLeaveType(['yearly_days' => '8', 'effective_year' => 2026, 'start_month' => 7], $study)))->toBeNull()
        ->and(LeaveType::query()->where('name', 'Exam leave')->exists())->toBeFalse()
        ->and(app(LeavePolicies::class)->for($study, 2026)?->yearly_days)->toBe(8.0);
});

it('reads days and years with a leading NUL byte or space as their digits (Phase L rm3)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    $nul = saveLeaveType(['name' => 'A', 'yearly_days' => "\x005", 'carries_forward' => true, 'carry_forward_cap' => "\x003", 'effective_year' => "\x002027"]);
    $space = saveLeaveType(['name' => 'B', 'yearly_days' => ' 5', 'carries_forward' => true, 'carry_forward_cap' => ' 3', 'effective_year' => ' 2027']);

    foreach ([$nul, $space] as $type) {
        $policy = app(LeavePolicies::class)->for($type, 2027);
        expect([$policy?->effective_year, $policy?->yearly_days, $policy?->carry_forward_cap])->toBe([2027, 5.0, 3.0]);
    }
});

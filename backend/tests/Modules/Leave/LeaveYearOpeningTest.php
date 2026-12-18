<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\Actions\RestoreLeaveType;
use App\Modules\Leave\Actions\SaveLeaveType;
use App\Modules\Leave\Actions\SaveLeaveYearStart;
use App\Modules\Leave\Jobs\OpenLeaveYears;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Ledger\OpenLeaveYear;
use App\Modules\Leave\Livewire\Balances\Index;
use App\Modules\Leave\Livewire\Types\Index as TypesIndex;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\RestoreStaff;
use App\Modules\People\Models\Staff;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveLedgers;

beforeEach(function (): void {
    // Leave year 2027 (the default January start), in March.
    Carbon::setTestNow('2027-03-15 10:00:00');
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * Each type's days of $staff in $year, by starting key: [granted, carried in, carried out, lapsed, balance].
 *
 * @return array<string, list<float>>
 */
function openedDays(Staff $staff, int $year): array
{
    $days = [];
    foreach (LeaveSystemKey::cases() as $key) {
        $balance = LeaveLedgers::balance($staff, $key, $year);
        $days[$key->value] = [$balance->granted, $balance->carriedForward, $balance->carriedOut, $balance->lapsed, $balance->balance];
    }

    return $days;
}

it('opens nothing on the daily run until the school has pressed Grant now once', function (): void {
    $staff = Staff::factory()->create();

    // The daily run seeds the starting types (T50) but opens no year: the school has never granted.
    LeaveLedgers::runDaily();
    expect(LeaveType::query()->count())->toBe(5)
        ->and(LeaveYearOpening::query()->count())->toBe(0)
        ->and(LeaveLedgerLine::query()->count())->toBe(0)
        ->and(LeavePolicyVersion::query()->whereNotNull('used_at')->count())->toBe(0);

    // The screen says so; its confirm does nothing unless the dialog was opened.
    Livewire::test(Index::class)->assertOk()->assertSee(__('leave.balances.never_granted'))->assertSee(__('leave.balances.not_granted'))
        ->call('confirmGrant');
    expect(LeaveYearOpening::query()->count())->toBe(0);

    Livewire::test(Index::class)->call('askGrant')
        ->assertSee(__('leave.balances.grant_warning'))
        ->assertSee('This fixes this year\'s leave days for every type. Check the leave types first.')
        ->call('confirmGrant')->assertSee(__('leave.balances.granted', ['year' => 2027]))
        ->assertDontSee(__('leave.balances.never_granted'));
    expect(LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_year', 2027)->count())->toBe(5)
        ->and(openedDays($staff, 2027)['casual'])->toBe([10.0, 0.0, 0.0, 0.0, 10.0]);

    // From then on the daily run opens a joiner on the day they join, and nothing twice.
    $joiner = Staff::factory()->create(['joined_on' => '2027-03-15']);
    $later = Staff::factory()->create(['joined_on' => '2027-03-16']);
    LeaveLedgers::runDaily();
    LeaveLedgers::runDaily();
    expect(openedDays($joiner, 2027)['casual'])->toBe([8.5, 0.0, 0.0, 0.0, 8.5])
        ->and(LeaveYearOpening::query()->where('staff_id', $later->id)->count())->toBe(0)
        ->and(LeaveLedgerLine::query()->where('staff_id', $joiner->id)->count())->toBe(5);
});

it('grants each type its yearly days at the start of the leave year, once however often it runs', function (): void {
    $staff = Staff::factory()->create();
    expect(LeaveLedgers::grantNow())->toBe(2027);
    LeaveLedgers::grantNow();
    LeaveLedgers::runDaily();

    expect(openedDays($staff, 2027))->toBe([
        'casual' => [10.0, 0.0, 0.0, 0.0, 10.0],
        'medical' => [10.0, 0.0, 0.0, 0.0, 10.0],
        'earned' => [12.0, 0.0, 0.0, 0.0, 12.0],
        'paternity' => [10.0, 0.0, 0.0, 0.0, 10.0],
        'maternity' => [180.0, 0.0, 0.0, 0.0, 180.0],
    ]);
    $opening = LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_type_id', LeaveLedgers::type(LeaveSystemKey::Earned)->id)->sole();
    expect($opening->granted_days)->toBe(12.0)->and($opening->carried_days)->toBe(0.0)
        ->and($opening->policy_version_id)->toBe(app(LeavePolicies::class)->for(LeaveLedgers::type(LeaveSystemKey::Earned), 2027)?->id);

    // The last evening of the year: still 2027 in Thimphu. Nothing new.
    Carbon::setTestNow('2027-12-31 17:59:00');
    LeaveLedgers::runDaily();
    expect(LeaveYearOpening::query()->where('staff_id', $staff->id)->count())->toBe(5);

    // 00:30 UTC on 1 January is 06:30 in Thimphu: 2028 opens, the old year closes, and a second run changes nothing.
    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();
    LeaveLedgers::runDaily();
    app(OpenLeaveYear::class)->handle($staff, 2028);

    expect(openedDays($staff, 2028))->toBe([
        'casual' => [10.0, 0.0, 0.0, 0.0, 10.0],
        'medical' => [10.0, 0.0, 0.0, 0.0, 10.0],
        'earned' => [12.0, 12.0, 0.0, 0.0, 24.0],
        'paternity' => [10.0, 0.0, 0.0, 0.0, 10.0],
        'maternity' => [180.0, 0.0, 0.0, 0.0, 180.0],
    ])->and(openedDays($staff, 2027))->toBe([
        'casual' => [10.0, 0.0, 0.0, 10.0, 0.0],
        'medical' => [10.0, 0.0, 0.0, 10.0, 0.0],
        'earned' => [12.0, 0.0, 12.0, 0.0, 0.0],
        'paternity' => [10.0, 0.0, 0.0, 10.0, 0.0],
        'maternity' => [180.0, 0.0, 0.0, 180.0, 0.0],
    ])->and(LeaveYearOpening::query()->where('staff_id', $staff->id)->count())->toBe(10)
        ->and(LeaveLedgerLine::query()->where('staff_id', $staff->id)->count())->toBe(5 + 5 + 4 + 2);
});

it('refuses changing the leave year start once a year was opened', function (): void {
    Staff::factory()->create();
    app(SaveLeaveYearStart::class)->handle(2);
    app(SaveLeaveYearStart::class)->handle(1);

    LeaveLedgers::grantNow();

    expect(refusedWith(fn () => app(SaveLeaveYearStart::class)->handle(7)))->toBe('month|leave.year_start.opened')
        ->and(refusedWith(fn () => app(SaveLeaveYearStart::class)->handle(1)))->toBe('month|leave.year_start.opened');
    Livewire::test(TypesIndex::class)->set('yearStartMonth', '7')->call('saveYearStart')
        ->assertHasErrors(['yearStartMonth' => __('leave.year_start.opened')]);
    expect(app(Settings::class)->fresh('leave.year_start_month')->int('leave.year_start_month'))->toBe(1);
});

it('prorates a joiner by the months left and grants nothing before they join', function (): void {
    $june = Staff::factory()->create(['joined_on' => '2027-06-10']);
    $april = Staff::factory()->create(['joined_on' => '2027-04-01']);
    $nextYear = Staff::factory()->create(['joined_on' => '2028-02-01']);
    LeaveLedgers::grantNow();

    // Not joined yet: nothing.
    expect(LeaveYearOpening::query()->whereIn('staff_id', [$june->id, $april->id, $nextYear->id])->count())->toBe(0);

    // On 1 April, April to December is 9 months: 10 x 9 / 12 = 7.5; 12 x 9 / 12 = 9; 180 x 9 / 12 = 135.
    Carbon::setTestNow('2027-04-01 01:00:00');
    LeaveLedgers::runDaily();
    expect(array_map(fn (array $days): float => $days[0], openedDays($april, 2027)))
        ->toBe(['casual' => 7.5, 'medical' => 7.5, 'earned' => 9.0, 'paternity' => 7.5, 'maternity' => 135.0])
        ->and(LeaveYearOpening::query()->where('staff_id', $june->id)->count())->toBe(0);

    // On 10 June, June to December is 7 months: 10 x 7 / 12 = 5.83, to the nearest half day 6; 12 x 7 / 12 = 7.
    Carbon::setTestNow('2027-06-10 01:00:00');
    LeaveLedgers::runDaily();
    expect(array_map(fn (array $days): float => $days[0], openedDays($june, 2027)))
        ->toBe(['casual' => 6.0, 'medical' => 6.0, 'earned' => 7.0, 'paternity' => 6.0, 'maternity' => 105.0]);

    // Opened for a year before they join: an opening with nothing granted, and no line.
    app(OpenLeaveYear::class)->handle($nextYear, 2027);
    expect(LeaveYearOpening::query()->where('staff_id', $nextYear->id)->pluck('granted_days')->unique()->values()->all())->toBe([0.0])
        ->and(LeaveLedgerLine::query()->where('staff_id', $nextYear->id)->count())->toBe(0);
});

it('grants a full year to a staff member with no joined date', function (): void {
    $staff = Staff::factory()->create(['joined_on' => null]);
    $before = Staff::factory()->create(['joined_on' => '2019-08-01']);
    $first = Staff::factory()->create(['joined_on' => '2027-01-01']);
    LeaveLedgers::grantNow();

    foreach ([$staff, $before, $first] as $member) {
        expect(array_map(fn (array $days): float => $days[0], openedDays($member, 2027)))
            ->toBe(['casual' => 10.0, 'medical' => 10.0, 'earned' => 12.0, 'paternity' => 10.0, 'maternity' => 180.0]);
    }
});

it('carries the earned balance up to the cap and lapses the rest; casual lapses whole', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    // Earned: 12 granted and 85 by hand (an opening balance) is 97, over the cap of 90. Casual: 10, 3 taken away.
    app(AdjustLeaveBalance::class)->handle($staff, LeaveLedgers::type(LeaveSystemKey::Earned), 85, 'Opening balance');
    app(AdjustLeaveBalance::class)->handle($staff, LeaveLedgers::type(LeaveSystemKey::Casual), -3, 'Correction');

    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();

    $earned2027 = LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2027);
    $earned2028 = LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028);
    $casual2027 = LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2027);
    expect([$earned2027->carriedOut, $earned2027->lapsed, $earned2027->balance])->toBe([90.0, 7.0, 0.0])
        ->and([$earned2028->carriedForward, $earned2028->granted, $earned2028->balance])->toBe([90.0, 12.0, 102.0])
        ->and([$casual2027->carriedOut, $casual2027->lapsed, $casual2027->balance])->toBe([0.0, 7.0, 0.0])
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2028)->balance)->toBe(10.0)
        ->and(LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_year', 2028)->where('leave_type_id', LeaveLedgers::type(LeaveSystemKey::Earned)->id)->sole()->carried_days)->toBe(90.0);

    // The year after: 102 is over the cap again, so 90 carries and 12 lapse.
    Carbon::setTestNow('2029-01-01 00:30:00');
    LeaveLedgers::runDaily();
    expect(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->lapsed)->toBe(12.0)
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2029)->balance)->toBe(102.0);
});

it('holds back waiting days in the closing year instead of carrying or lapsing them', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    // Asked on 29 December for days in that year, still waiting when 2028 opens (Review Focus 1).
    Carbon::setTestNow('2027-12-29 04:00:00');
    LeaveLedgers::waiting($staff, LeaveSystemKey::Earned, '2027-12-29', '2027-12-31', 3, 2027);
    LeaveLedgers::waiting($staff, LeaveSystemKey::Casual, '2027-12-20', '2027-12-21', 2, 2027);

    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();

    $earned2027 = LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2027);
    $casual2027 = LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2027);
    // Earned: 12 less the 3 waiting is 9, all carried; the 3 stay in 2027. Casual: 10 less 2 is 8, lapsed.
    expect([$earned2027->carriedOut, $earned2027->lapsed, $earned2027->balance, $earned2027->waiting, $earned2027->available])->toBe([9.0, 0.0, 3.0, 3.0, 0.0])
        ->and([$casual2027->carriedOut, $casual2027->lapsed, $casual2027->balance, $casual2027->waiting, $casual2027->available])->toBe([0.0, 8.0, 2.0, 2.0, 0.0])
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->balance)->toBe(21.0)
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2028)->balance)->toBe(10.0);
});

it('ends the closed year at 0 once nothing waits', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $earned = LeaveLedgers::waiting($staff, LeaveSystemKey::Earned, '2027-12-29', '2027-12-31', 3, 2027);
    $casual = LeaveLedgers::waiting($staff, LeaveSystemKey::Casual, '2027-12-20', '2027-12-21', 2, 2027);

    Carbon::setTestNow('2028-01-03 04:00:00');
    LeaveLedgers::runDaily();

    // Decided on 3 January: approving takes the days from 2027, rejecting lapses them there.
    LeaveLedgers::approve($earned);
    LeaveLedgers::reject($casual);

    foreach ([LeaveSystemKey::Earned, LeaveSystemKey::Casual] as $key) {
        $closed = LeaveLedgers::balance($staff, $key, 2027);
        expect([$closed->balance, $closed->waiting, $closed->available])->toBe([0.0, 0.0, 0.0])
            ->and(LeaveLedgers::ledgerSum($staff, $key, 2027))->toBe(0.0);
    }
    expect(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2027)->taken)->toBe(3.0)
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2027)->lapsed)->toBe(10.0)
        // The new year's carry-forward never counted the held days.
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->balance)->toBe(21.0);
});

it('does not carry a negative balance', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    // 14 days of earned leave taken of 12 (a request approved over the balance, as an office correction may leave it).
    LeaveLedgers::takeOverBalance(LeaveLedgers::waiting($staff, LeaveSystemKey::Earned, '2027-05-03', '2027-05-20', 14, 2027));
    expect(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2027)->balance)->toBe(-2.0);

    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();

    $closed = LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2027);
    expect([$closed->carriedOut, $closed->lapsed, $closed->balance])->toBe([0.0, 0.0, -2.0])
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->balance)->toBe(12.0)
        ->and(LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_year', 2028)->where('leave_type_id', LeaveLedgers::type(LeaveSystemKey::Earned)->id)->sole()->carried_days)->toBe(0.0);
});

it('opens a type added mid-year with its full days', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();

    Carbon::setTestNow('2027-06-01 04:00:00');
    $study = app(SaveLeaveType::class)->handle(null, ['name' => 'Study leave', 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => '6', 'carries_forward' => false, 'carry_forward_cap' => null, 'effective_year' => 2027]);
    // An archived type, and a type with no policy for the year, are not opened.
    $archived = LeaveType::factory()->create(['archived_at' => now()]);
    LeavePolicyVersion::factory()->create(['leave_type_id' => $archived->id, 'effective_year' => 2027]);
    $later = LeaveType::factory()->create();
    LeavePolicyVersion::factory()->create(['leave_type_id' => $later->id, 'effective_year' => 2028]);

    Carbon::setTestNow('2027-06-02 00:30:00');
    LeaveLedgers::runDaily();

    expect(LeaveLedgers::balance($staff, $study, 2027)->granted)->toBe(6.0)
        ->and(LeaveYearOpening::query()->whereIn('leave_type_id', [$archived->id, $later->id])->count())->toBe(0)
        ->and(LeaveYearOpening::query()->where('staff_id', $staff->id)->count())->toBe(6);
});

it('marks the policy version used, so it can no longer be changed', function (): void {
    Staff::factory()->create();
    LeaveLedgers::grantNow();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    $version = LeavePolicyVersion::query()->where('leave_type_id', $casual->id)->sole();
    $usedAt = $version->used_at ?? throw new LogicException('The version was not marked used.');
    expect(LeavePolicyVersion::query()->whereNull('used_at')->count())->toBe(0)
        ->and(app(LeavePolicies::class)->isOpened($casual, 2027))->toBeTrue()
        ->and(app(LeavePolicies::class)->isOpened($casual, 2028))->toBeFalse();

    $save = fn (string $days, int $year) => app(SaveLeaveType::class)->handle($casual, ['name' => 'Casual leave', 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => $days, 'carries_forward' => false, 'carry_forward_cap' => null, 'effective_year' => $year]);
    expect(refusedWith(fn () => $save('12', 2027)))->toBe('effective_year|leave.policy.year_opened');
    // The same days, or a change from next year, go through.
    $save('10', 2027);
    $save('12', 2028);
    expectViolation(fn () => $version->refresh()->forceFill(['yearly_days' => 11])->save(), 'leave_policy_versions_freeze');

    // Opened again (a joiner), the version keeps the first time it was used.
    Carbon::setTestNow('2027-04-01 01:00:00');
    Staff::factory()->create(['joined_on' => '2027-04-01']);
    LeaveLedgers::runDaily();
    expect($version->refresh()->used_at?->equalTo($usedAt))->toBeTrue();
});

it('refuses a new version for a year already opened on a version carried from an earlier year', function (): void {
    // Ruling T113: the only version is 2026's; 2027 is opened on it, so 2027 can no longer get its own.
    $staff = Staff::factory()->create();
    $type = LeaveType::factory()->create(['name' => 'Study leave']);
    $carried = LeavePolicyVersion::factory()->create(['leave_type_id' => $type->id, 'effective_year' => 2026, 'yearly_days' => 4]);
    $policies = app(LeavePolicies::class);
    expect($policies->isOpened($type, 2027))->toBeFalse();

    app(OpenLeaveYear::class)->handle($staff, 2027);

    expect($carried->refresh()->used_at)->not->toBeNull()
        ->and(LeaveLedgers::balance($staff, $type, 2027)->granted)->toBe(4.0)
        ->and($policies->isOpened($type, 2027))->toBeTrue()
        ->and($policies->isOpened($type, 2026))->toBeFalse();

    $save = fn (string $days, int $year) => app(SaveLeaveType::class)->handle($type, ['name' => 'Study leave', 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => $days, 'carries_forward' => false, 'carry_forward_cap' => null, 'effective_year' => $year]);
    expect(refusedWith(fn () => $save('7', 2027)))->toBe('effective_year|leave.policy.year_opened')
        ->and(LeavePolicyVersion::query()->where('leave_type_id', $type->id)->count())->toBe(1);
    // What is in force already, and next year, go through.
    $save('4', 2027);
    $save('7', 2028);
    expect($policies->for($type, 2027)?->id)->toBe($carried->id)
        ->and($policies->for($type, 2028)?->yearly_days)->toBe(7.0);
});

it('follows a July leave year start', function (): void {
    app(SaveLeaveYearStart::class)->handle(7);
    // 15 March 2027 is in the leave year that started on 1 July 2026.
    $staff = Staff::factory()->create();
    $joiner = Staff::factory()->create(['joined_on' => '2026-10-15']);
    expect(LeaveLedgers::grantNow())->toBe(2026);

    // October to June is 9 months: 10 x 9 / 12 = 7.5.
    expect(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2026)->granted)->toBe(10.0)
        ->and(LeaveLedgers::balance($joiner, LeaveSystemKey::Casual, 2026)->granted)->toBe(7.5)
        ->and(LeaveYearOpening::query()->where('leave_year', 2027)->count())->toBe(0);

    // 30 June is still 2026; on 1 July 2027 the year 2027 opens and 2026 closes.
    Carbon::setTestNow('2027-06-30 12:00:00');
    LeaveLedgers::runDaily();
    expect(LeaveYearOpening::query()->where('leave_year', 2027)->count())->toBe(0);

    Carbon::setTestNow('2027-07-01 00:30:00');
    LeaveLedgers::runDaily();
    expect(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2027)->granted)->toBe(10.0)
        ->and(LeaveLedgers::balance($joiner, LeaveSystemKey::Casual, 2027)->granted)->toBe(10.0)
        ->and(LeaveLedgers::balance($joiner, LeaveSystemKey::Casual, 2026)->lapsed)->toBe(7.5)
        ->and(LeaveLedgers::balance($joiner, LeaveSystemKey::Earned, 2027)->carriedForward)->toBe(9.0);
});

it('grants the right year when the start moves later after the types were seeded, in the screens\' order (review I1)', function (): void {
    $staff = Staff::factory()->create();

    // 1. The office opens Leave types in March 2027: the starting types are seeded for 2027 (a January start).
    Livewire::test(TypesIndex::class)->assertOk();
    expect(LeavePolicyVersion::query()->pluck('effective_year')->unique()->values()->all())->toBe([2027]);

    // 2. On the same screen it moves the start to July: the current leave year is now 2026 (July 2026 to June 2027),
    //    and every version set for "this year" moves with it.
    Livewire::test(TypesIndex::class)->set('yearStartMonth', '7')->call('saveYearStart')->assertHasNoErrors();
    expect(LeavePolicyVersion::query()->pluck('effective_year')->unique()->values()->all())->toBe([2026]);

    // 3. Grant now grants 2026, and says so, by the name its people use (browser test M7).
    Livewire::test(Index::class)->call('askGrant')->call('confirmGrant')
        ->assertSee(__('leave.balances.granted', ['year' => '2026-27']));
    expect(LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_year', 2026)->count())->toBe(5)
        ->and(openedDays($staff, 2026)['casual'])->toBe([10.0, 0.0, 0.0, 0.0, 10.0]);

    // 4. The daily run then opens 2027 on 1 July, under the same versions.
    Carbon::setTestNow('2027-07-01 00:30:00');
    LeaveLedgers::runDaily();
    expect(openedDays($staff, 2027)['earned'])->toBe([12.0, 12.0, 0.0, 0.0, 24.0]);
});

it('moves "next year" versions with the start too, and moves them back when the start moves earlier (review I1)', function (): void {
    // The daily run seeds the starting types (2027); a type is added for next year (2028) only.
    LeaveLedgers::runDaily();
    $study = app(SaveLeaveType::class)->handle(null, ['name' => 'Study leave', 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => '5', 'carries_forward' => false, 'carry_forward_cap' => null, 'effective_year' => 2028]);
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    savePolicy($casual, 2028, '12', false, null);
    $years = fn (LeaveType $type): array => LeavePolicyVersion::query()->where('leave_type_id', $type->id)->orderBy('effective_year')->pluck('effective_year')->all();
    $moves = fn (): int => AuditEvent::query()->whereIn('subject_id', LeavePolicyVersion::query()->pluck('id'))
        ->get()->filter(fn (AuditEvent $event): bool => array_key_exists('effective_year', $event->before ?? []))->count();

    // Later in the calendar (July): 2027 becomes 2026 and 2028 becomes 2027, the lower one first.
    app(SaveLeaveYearStart::class)->handle(7);
    expect($years($casual))->toBe([2026, 2027])
        ->and($years($study))->toBe([2027])
        ->and(app(LeavePolicies::class)->for($casual, 2027)?->yearly_days)->toBe(12.0)
        ->and($moves())->toBe(7);

    // A month that keeps March in the same leave year moves nothing.
    app(SaveLeaveYearStart::class)->handle(4);
    expect($years($casual))->toBe([2026, 2027])->and($moves())->toBe(7);

    // Back to February, before March: both move up again, the higher one first.
    app(SaveLeaveYearStart::class)->handle(2);
    expect($years($casual))->toBe([2027, 2028])
        ->and($years($study))->toBe([2028])
        ->and($moves())->toBe(14);
});

it('refuses Grant now in words when it would open nothing, and grants nothing (review I1)', function (): void {
    // No staff member has joined yet (the admin's own record starts next month): nothing to grant, and the screen
    // says so instead of "granted".
    $records = Staff::query()->get();
    $records->each(fn (Staff $record) => $record->forceFill(['joined_on' => '2027-04-01'])->save());
    Livewire::test(Index::class)->call('askGrant')->call('confirmGrant')
        ->assertSee(__('leave.balances.nothing_to_grant', ['year' => 2027]))->assertDontSee(__('leave.balances.granted', ['year' => 2027]))
        ->assertHasErrors(['formError' => __('leave.balances.nothing_to_grant', ['year' => 2027])]);
    expect(refusedWith(fn () => LeaveLedgers::grantNow()))->toBe('grant|leave.balances.nothing_to_grant')
        ->and(LeaveYearOpening::query()->count())->toBe(0);

    // A staff member, but no type has a policy in force this year (each set for next year only).
    $staff = Staff::factory()->create();
    expect($records)->not->toBeEmpty();
    LeavePolicyVersion::query()->get()->each(fn (LeavePolicyVersion $version) => $version->forceFill(['effective_year' => 2028])->save());
    expect(refusedWith(fn () => LeaveLedgers::grantNow()))->toBe('grant|leave.balances.nothing_to_grant')
        ->and(LeaveYearOpening::query()->count())->toBe(0);

    // With this year's policy back it grants; pressed again it opens nothing new and still answers the year.
    LeavePolicyVersion::query()->get()->each(fn (LeavePolicyVersion $version) => $version->forceFill(['effective_year' => 2027])->save());
    expect(LeaveLedgers::grantNow())->toBe(2027)
        ->and(LeaveLedgers::grantNow())->toBe(2027)
        ->and(LeaveYearOpening::query()->where('staff_id', $staff->id)->count())->toBe(5);
});

it('schedules the daily opening at 00:30 UTC for every active school', function (): void {
    // Ruling T121: 06:30 in Thimphu, after the school's day has turned.
    [$a, $b] = twoSchools();
    $b->forceFill(['is_active' => false])->save();
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === OpenLeaveYears::SCHEDULE);
    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('30 0 * * *');

    $event?->run(app());

    $schools = Queue::pushed(OpenLeaveYears::class)->map(fn (mixed $job): string => $job instanceof OpenLeaveYears ? $job->schoolId : '')->all();
    expect(in_array($a->id, $schools, true))->toBeTrue()
        ->and(in_array($b->id, $schools, true))->toBeFalse();
});

/** Saves $type's policy for $year through SaveLeaveType, keeping its name, paid and counting. */
function savePolicy(LeaveType $type, int $year, string $days, bool $carries, ?string $cap): void
{
    app(SaveLeaveType::class)->handle($type, [
        'name' => $type->name, 'is_paid' => $type->is_paid, 'counting' => $type->counting->value,
        'yearly_days' => $days, 'carries_forward' => $carries, 'carry_forward_cap' => $cap, 'effective_year' => $year,
    ]);
}

it('carries under the new year\'s policy: its cap, or all of it with no cap (T117, L2 review m6)', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $earned = LeaveLedgers::type(LeaveSystemKey::Earned);
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    // 2027: earned carries up to 90, casual lapses whole. 2028: earned carries up to 5, casual carries with no cap.
    savePolicy($earned, 2028, '12', true, '5');
    savePolicy($casual, 2028, '10', true, null);

    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();

    $earned2027 = LeaveLedgers::balance($staff, $earned, 2027);
    $casual2027 = LeaveLedgers::balance($staff, $casual, 2027);
    expect([$earned2027->carriedOut, $earned2027->lapsed, $earned2027->balance])->toBe([5.0, 7.0, 0.0])
        ->and(LeaveLedgers::balance($staff, $earned, 2028)->balance)->toBe(17.0)
        ->and([$casual2027->carriedOut, $casual2027->lapsed, $casual2027->balance])->toBe([10.0, 0.0, 0.0])
        ->and(LeaveLedgers::balance($staff, $casual, 2028)->balance)->toBe(20.0);
});

it('opens a person, type and year once at the database (L2 review m6)', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $opening = LeaveYearOpening::query()->where('staff_id', $staff->id)->firstOrFail();

    expectViolation(fn () => LeaveYearOpening::factory()->create([
        'staff_id' => $opening->staff_id, 'leave_type_id' => $opening->leave_type_id, 'leave_year' => $opening->leave_year, 'policy_version_id' => $opening->policy_version_id,
    ]), 'leave_year_openings_once_unique');
});

it('closes the last opened year through the years a type was archived, so its balance is carried or lapsed (L2 review m3)', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $earned = LeaveLedgers::type(LeaveSystemKey::Earned);
    // 2 days of 2027's 12 wait (asked before the turn of the year); earned leave is archived through all of 2028.
    $waiting = LeaveLedgers::waiting($staff, $earned, '2027-12-06', '2027-12-07', 2, 2027);
    app(ArchiveLeaveType::class)->handle($earned);
    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();
    expect(LeaveYearOpening::query()->where('leave_type_id', $earned->id)->where('leave_year', 2028)->exists())->toBeFalse();

    // Restored in 2029: 2028 is opened first with nothing granted, carrying 2027's 10 free days; 2029 carries them on.
    Carbon::setTestNow('2029-01-01 00:30:00');
    app(RestoreLeaveType::class)->handle($earned);
    LeaveLedgers::runDaily();

    $gap = LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_type_id', $earned->id)->where('leave_year', 2028)->sole();
    $closed = LeaveLedgers::balance($staff, $earned, 2027);
    expect([$gap->granted_days, $gap->carried_days])->toBe([0.0, 10.0])
        ->and([$closed->carriedOut, $closed->lapsed, $closed->balance, $closed->waiting])->toBe([10.0, 0.0, 2.0, 2.0])
        ->and(LeaveLedgers::balance($staff, $earned, 2028)->balance)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2029)->balance)->toBe(22.0);

    // The request held back in 2027 lapses there when turned down: 2027 is closed, so it ends at 0.
    LeaveLedgers::reject($waiting);
    expect(LeaveLedgers::balance($staff, $earned, 2027)->balance)->toBe(0.0)
        ->and(LeaveLedgers::ledgerSum($staff, $earned, 2027))->toBe(0.0);
});

it('opens the gap years for a staff member archived and restored, over two years, carrying nothing (review minor 6, owner decision D30)', function (): void {
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    // Archived through all of 2028 and 2029; restored on 2 January 2030.
    app(ArchiveStaff::class)->handle($staff);
    foreach (['2028-01-01', '2029-01-01'] as $day) {
        Carbon::setTestNow($day.' 00:30:00');
        LeaveLedgers::runDaily();
    }
    expect(LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_year', '>', 2027)->exists())->toBeFalse();

    Carbon::setTestNow('2030-01-02 00:30:00');
    app(RestoreStaff::class)->handle($staff->refresh());
    LeaveLedgers::runDaily();

    // Back after more than a year: what 2027 held lapsed when they were restored (D30), so the two gap years, each
    // opened with nothing granted, carry nothing, and 2030 starts from its full grant alone.
    $openings = fn (LeaveSystemKey $key): array => LeaveYearOpening::query()->where('staff_id', $staff->id)
        ->where('leave_type_id', LeaveLedgers::type($key)->id)->orderBy('leave_year')->get()
        ->map(fn (LeaveYearOpening $o): array => [$o->leave_year, $o->granted_days, $o->carried_days])->all();
    expect($openings(LeaveSystemKey::Earned))->toBe([[2027, 12.0, 0.0], [2028, 0.0, 0.0], [2029, 0.0, 0.0], [2030, 12.0, 0.0]])
        ->and($openings(LeaveSystemKey::Casual))->toBe([[2027, 10.0, 0.0], [2028, 0.0, 0.0], [2029, 0.0, 0.0], [2030, 10.0, 0.0]])
        ->and(openedDays($staff, 2027)['casual'])->toBe([10.0, 0.0, 0.0, 10.0, 0.0])
        ->and(openedDays($staff, 2027)['earned'])->toBe([12.0, 0.0, 0.0, 12.0, 0.0])
        ->and(openedDays($staff, 2028)['earned'])->toBe([0.0, 0.0, 0.0, 0.0, 0.0])
        ->and(openedDays($staff, 2029)['casual'])->toBe([0.0, 0.0, 0.0, 0.0, 0.0])
        ->and(openedDays($staff, 2030)['earned'])->toBe([12.0, 0.0, 0.0, 0.0, 12.0])
        ->and(openedDays($staff, 2030)['casual'])->toBe([10.0, 0.0, 0.0, 0.0, 10.0]);
    foreach ([2027, 2028, 2029] as $year) {
        expect(LeaveLedgers::ledgerSum($staff, LeaveSystemKey::Earned, $year))->toBe(0.0);
    }
});

it('opens everyone else when one staff member fails, then fails the daily run (review minor 7)', function (): void {
    Exceptions::fake();
    // Two whose 2027 casual balance cannot lapse in one line (over 9999.9 days, as no Action allows), then one fine.
    $broken = [Staff::factory()->create(), Staff::factory()->create()];
    $fine = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    foreach ($broken as $staff) {
        LeaveLedgerLine::factory()->count(2)->create(['staff_id' => $staff->id, 'leave_type_id' => $casual->id, 'days' => 9000]);
    }

    Carbon::setTestNow('2028-01-01 00:30:00');
    expect(fn () => LeaveLedgers::runDaily())->toThrow(QueryException::class);

    // The others are opened; the two are not (each its own transaction), and the second's failure is reported.
    expect(LeaveYearOpening::query()->where('staff_id', $fine->id)->where('leave_year', 2028)->count())->toBe(5)
        ->and(LeaveYearOpening::query()->whereIn('staff_id', [$broken[0]->id, $broken[1]->id])->where('leave_year', 2028)->exists())->toBeFalse();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), $broken[1]->id) || str_contains($e->getMessage(), 'numeric field overflow'));
});

it('reports an earlier person\'s failure when a later one meets a changed start month (Phase L rm2)', function (): void {
    Exceptions::fake();
    // One whose 2027 casual balance cannot lapse in one line (as in the test above), then one fine.
    $broken = Staff::factory()->create();
    Staff::factory()->create();
    LeaveLedgers::grantNow();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    LeaveLedgerLine::factory()->count(2)->create(['staff_id' => $broken->id, 'leave_type_id' => $casual->id, 'days' => 9000]);

    // The start month changes once the broken person's opening has rolled back: the next person is refused.
    $moved = false;
    Events::listen(TransactionRolledBack::class, function () use (&$moved): void {
        if (! $moved) {
            $moved = true;
            SchoolSetting::query()->updateOrCreate(['key' => LeavePolicies::START_MONTH], ['value' => 7]);
        }
    });

    Carbon::setTestNow('2028-01-01 00:30:00');
    expect(refusedWith(fn () => app(OpenLeaveYear::class)->everyone(2028)))->toBe('grant|leave.balances.year_start_changed');

    expect($moved)->toBeTrue();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), 'numeric field overflow'));
});

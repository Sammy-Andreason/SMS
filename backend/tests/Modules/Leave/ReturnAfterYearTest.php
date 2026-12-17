<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Ledger\OpenLeaveYear;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveReturn;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\RestoreStaff;
use App\Modules\People\Events\StaffRestored;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveLedgers;

/*
 * Staff who leave and come back (owner decision D30): someone restored a year or more after they were archived starts
 * from zero carried leave, plus the full grant for the year they return. What was left of their last leave year lapses
 * when they are restored, so nothing is carried through the years they were away; their waiting requests keep their
 * days. Someone back within a year carries as before. Leave years start in January.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-15 04:00:00');
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** Sonam, granted 2027 (casual 10, earned 12 carried up to 90), with 2 earned days waiting; archived now. */
function awayFromNow(): Staff
{
    $staff = Staff::factory()->create(['name' => 'Sonam Wangchuk', 'joined_on' => '2020-06-01']);
    LeaveLedgers::grantNow();
    LeaveLedgers::waiting($staff, LeaveSystemKey::Earned, '2027-04-05', '2027-04-06', 2, 2027);
    app(ArchiveStaff::class)->handle($staff);

    return $staff;
}

it('lapses what was left when someone is restored a year or more after leaving, and grants the return year in full', function (): void {
    $staff = awayFromNow();

    // Back on 20 March 2028, a year and five days later.
    Carbon::setTestNow('2028-03-20 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());

    $lapses = LeaveLedgerLine::query()->where('staff_id', $staff->id)->where('kind', LedgerKind::Lapse)->orderBy('days')->get();
    expect($lapses->map(fn (LeaveLedgerLine $line): array => [$line->leave_type_id, $line->days, $line->leave_year, $line->opening_id, $line->leave_request_id])->all())->toEqualCanonicalizing([
        [LeaveLedgers::type(LeaveSystemKey::Casual)->id, -10.0, 2027, null, null],
        [LeaveLedgers::type(LeaveSystemKey::Medical)->id, -10.0, 2027, null, null],
        [LeaveLedgers::type(LeaveSystemKey::Paternity)->id, -10.0, 2027, null, null],
        [LeaveLedgers::type(LeaveSystemKey::Maternity)->id, -180.0, 2027, null, null],
        // The 2 waiting days stay held back in 2027.
        [LeaveLedgers::type(LeaveSystemKey::Earned)->id, -10.0, 2027, null, null],
    ])->and($lapses->first()?->note)->toBe('Back after a year or more away (archived on 15 Mar 2027): leave left from before lapses.');
    $earned = LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2027);
    expect([$earned->lapsed, $earned->balance, $earned->waiting, $earned->available])->toBe([10.0, 2.0, 2.0, 0.0]);

    // The daily run opens 2028: nothing carried, the year's full grant.
    LeaveLedgers::runDaily();
    $opening = LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_type_id', LeaveLedgers::type(LeaveSystemKey::Earned)->id)->where('leave_year', 2028)->sole();
    expect([$opening->granted_days, $opening->carried_days])->toBe([12.0, 0.0])
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->balance)->toBe(12.0)
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2028)->balance)->toBe(10.0)
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2027)->balance)->toBe(0.0);
});

it('lapses nothing for someone back within a year, who carries as before', function (): void {
    $staff = awayFromNow();

    // Back on 14 March 2028, a day short of a year.
    Carbon::setTestNow('2028-03-14 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());
    LeaveLedgers::runDaily();

    expect(LeaveLedgerLine::query()->where('staff_id', $staff->id)->where('kind', LedgerKind::Lapse)->whereNull('opening_id')->exists())->toBeFalse()
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->balance)->toBe(22.0);
});

it('counts a year away to the moment: back exactly a year later, what was left lapses', function (): void {
    $staff = awayFromNow();

    Carbon::setTestNow('2028-03-15 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());

    expect(LeaveLedgers::balance($staff, LeaveSystemKey::Casual, 2027)->balance)->toBe(0.0);
});

it('carries nothing through the years skipped by someone away for two years', function (): void {
    $staff = awayFromNow();

    // Back on 15 March 2029 at the same moment, two years later: 2028 is a gap year, opened with nothing.
    Carbon::setTestNow('2029-03-15 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());
    LeaveLedgers::runDaily();

    $earned = fn (int $year): array => [LeaveLedgers::balance($staff, LeaveSystemKey::Earned, $year)->carriedForward, LeaveLedgers::balance($staff, LeaveSystemKey::Earned, $year)->balance];
    expect($earned(2028))->toBe([0.0, 0.0])
        ->and($earned(2029))->toBe([0.0, 12.0]);
});

it('lapses nothing when the school never granted leave, and nothing for someone restored who was not archived', function (): void {
    $staff = Staff::factory()->create();
    app(ArchiveStaff::class)->handle($staff);
    Carbon::setTestNow('2029-03-15 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());
    app(RestoreStaff::class)->handle($staff->refresh());

    expect(LeaveLedgerLine::query()->exists())->toBeFalse();
});

it('lapses only free days, to the half day', function (): void {
    $staff = Staff::factory()->create(['joined_on' => '2020-06-01']);
    LeaveLedgers::grantNow();
    // Casual: all 10 waiting, nothing free. Medical: 9 of 10 waiting, 1 free. Paternity: 9.5 waiting, half a day free.
    LeaveLedgers::waiting($staff, LeaveSystemKey::Casual, '2027-04-05', '2027-04-16', 10, 2027);
    LeaveLedgers::waiting($staff, LeaveSystemKey::Medical, '2027-05-03', '2027-05-13', 9, 2027);
    LeaveLedgers::waiting($staff, LeaveSystemKey::Paternity, '2027-06-01', '2027-06-14', 9.5, 2027);
    app(ArchiveStaff::class)->handle($staff);

    Carbon::setTestNow('2028-03-20 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());

    $lapsed = fn (LeaveSystemKey $key): float => (float) LeaveLedgerLine::query()->where('staff_id', $staff->id)
        ->where('leave_type_id', LeaveLedgers::type($key)->id)->where('leave_year', 2027)->where('kind', LedgerKind::Lapse)->sum('days') + 0.0;
    expect($lapsed(LeaveSystemKey::Casual))->toBe(0.0)
        ->and($lapsed(LeaveSystemKey::Medical))->toBe(-1.0)
        ->and($lapsed(LeaveSystemKey::Paternity))->toBe(-0.5);
});

it('never lapses the leave year already opened for them when they return', function (): void {
    $staff = Staff::factory()->create(['joined_on' => '2020-06-01']);
    LeaveLedgers::grantNow();
    app(ArchiveStaff::class)->handle($staff);
    // 2028 opened for them while archived (as no run does): it is the current year when they return, and stays. Not for
    // maternity leave, archived first (the last type made, so the last looked at): its 2027 still lapses.
    Carbon::setTestNow('2028-01-01 00:30:00');
    $maternity = LeaveLedgers::type(LeaveSystemKey::Maternity);
    app(ArchiveLeaveType::class)->handle($maternity);
    app(OpenLeaveYear::class)->handle($staff->refresh(), 2028);

    Carbon::setTestNow('2028-03-20 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());

    $returnLapses = LeaveLedgerLine::query()->where('staff_id', $staff->id)->whereNull('opening_id')->whereNull('leave_request_id')->get();
    expect($returnLapses->map(fn (LeaveLedgerLine $line): array => [$line->leave_type_id, $line->leave_year, $line->days])->all())->toBe([[$maternity->id, 2027, -180.0]])
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->balance)->toBe(24.0);
});

it('restores only in a school', function (): void {
    $staff = Staff::factory()->create();
    app(ArchiveStaff::class)->handle($staff);
    ActsInSchool::none();

    expect(fn () => app(RestoreStaff::class)->handle($staff))->toThrow(MissingSchoolContext::class);
});

it('carries nothing of the days a request gives back between the return and the opening of the return year (review I2)', function (): void {
    $staff = awayFromNow();
    Carbon::setTestNow('2028-03-20 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());

    // The 2 earned days waiting in 2027 are turned down before the night run: 2027 is not closed yet, so they come back.
    LeaveLedgers::reject(LeaveRequest::query()->where('staff_id', $staff->id)->sole());
    expect(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2027)->balance)->toBe(2.0);

    LeaveLedgers::runDaily();
    $old = LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2027);
    expect([$old->carriedOut, $old->lapsed, $old->balance])->toBe([0.0, 12.0, 0.0])
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->carriedForward)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, LeaveSystemKey::Earned, 2028)->balance)->toBe(12.0);
});

it('carries nothing of days recorded late against the year they returned from, before or after the return year opens (review I2)', function (): void {
    // Granted and archived on 5 January 2027; back on 10 January 2028, inside the 30 days for 2027.
    Carbon::setTestNow('2027-01-05 04:00:00');
    $staff = Staff::factory()->create(['joined_on' => '2020-06-01']);
    LeaveLedgers::grantNow();
    app(ArchiveStaff::class)->handle($staff);
    Carbon::setTestNow('2028-01-10 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());
    $earned = LeaveLedgers::type(LeaveSystemKey::Earned);

    // Before the night run: an ordinary line in 2027, lapsed at its close.
    app(AdjustLeaveBalance::class)->handle($staff, $earned, 3, 'Days owed from December', 2027);
    LeaveLedgers::runDaily();
    expect(LeaveLedgers::balance($staff, $earned, 2027)->carriedOut)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2027)->balance)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2028)->balance)->toBe(12.0);

    // After it: the recount lapses them too.
    app(AdjustLeaveBalance::class)->handle($staff, $earned, 2, 'Two more days owed', 2027);
    expect(LeaveLedgers::balance($staff, $earned, 2027)->carriedOut)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2027)->lapsed)->toBe(17.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2028)->balance)->toBe(12.0);
});

it('tells of a restore once, from the row as it is, whatever the caller holds (review M1)', function (): void {
    $staff = awayFromNow();
    $stale = Staff::query()->findOrFail($staff->id);
    Carbon::setTestNow('2028-03-20 04:00:00');
    Event::fake([StaffRestored::class]);

    app(RestoreStaff::class)->handle($staff->refresh());
    app(RestoreStaff::class)->handle($stale);

    Event::assertDispatchedTimes(StaffRestored::class, 1);
    Event::assertDispatched(StaffRestored::class, fn (StaffRestored $e): bool => $e->archivedAt->toIso8601ZuluString() === '2027-03-15T04:00:00Z');
});

it('undoes the restore when the lapse fails (review M3)', function (): void {
    $staff = awayFromNow();
    Carbon::setTestNow('2028-03-20 04:00:00');
    Event::listen(StaffRestored::class, fn () => throw new RuntimeException('A later listener failed.'));

    expect(fn () => app(RestoreStaff::class)->handle($staff->refresh()))->toThrow(RuntimeException::class, 'A later listener failed.');
    expect(Staff::query()->findOrFail($staff->id)->archived_at)->not->toBeNull()
        ->and(LeaveLedgerLine::query()->where('staff_id', $staff->id)->whereNull('opening_id')->whereNull('leave_request_id')->exists())->toBeFalse();
});

/**
 * Pema, a facilitator who can sign in, granted 2027 with all 12 earned days waiting (nothing free), archived at $from and
 * restored at $back: so no lapse is written at the return (review N1). Returns the waiting request and Pema's login.
 *
 * @return array{LeaveRequest, User}
 */
function awayWithNothingFree(string $from, string $back): array
{
    Carbon::setTestNow($from);
    $school = app(CurrentSchool::class)->require();
    ActsInSchool::none();
    $user = ActsInSchool::userWithRole($school, Role::Facilitator, 'pema@example.com');
    $staff = ActsInSchool::staffOf($school, 'pema@example.com');
    ActsInSchool::setupAdmin($school);
    $staff->forceFill(['joined_on' => '2020-06-01'])->save();
    LeaveLedgers::grantNow();
    $request = LeaveLedgers::waiting($staff, LeaveSystemKey::Earned, '2027-04-05', '2027-04-20', 12, 2027);
    app(ArchiveStaff::class)->handle($staff->refresh());

    Carbon::setTestNow($back);
    app(RestoreStaff::class)->handle($staff->refresh());
    expect(LeaveLedgerLine::query()->where('staff_id', $staff->id)->where('kind', LedgerKind::Lapse)->where('leave_type_id', LeaveLedgers::type(LeaveSystemKey::Earned)->id)->exists())->toBeFalse();

    return [$request->refresh(), $user];
}

/**
 * Pema's earned leave in $year: [carried in, carried out, balance].
 *
 * @return list<float>
 */
function pemaEarned(LeaveRequest $request, int $year): array
{
    $b = LeaveLedgers::balance(Staff::query()->findOrFail($request->staff_id), LeaveSystemKey::Earned, $year);

    return [$b->carriedForward, $b->carriedOut, $b->balance];
}

it('carries nothing of days a reject gives back in the gap, when nothing was free at the return (review N1)', function (): void {
    [$request] = awayWithNothingFree('2027-03-15 04:00:00', '2028-03-20 04:00:00');

    LeaveLedgers::reject($request);
    LeaveLedgers::runDaily();

    expect(pemaEarned($request, 2027))->toBe([0.0, 0.0, 0.0])
        ->and(pemaEarned($request, 2028))->toBe([0.0, 0.0, 12.0]);
});

it('carries nothing of days a cancel gives back in the gap, when nothing was free at the return (review N1)', function (): void {
    [$request, $pema] = awayWithNothingFree('2027-03-15 04:00:00', '2028-03-20 04:00:00');

    ActsInSchool::signedIn(app(CurrentSchool::class)->require(), $pema);
    app(CancelLeave::class)->handle($request);
    LeaveLedgers::runDaily();

    expect(pemaEarned($request, 2027))->toBe([0.0, 0.0, 0.0])
        ->and(pemaEarned($request, 2028))->toBe([0.0, 0.0, 12.0]);
});

it('carries nothing of days recorded late, when nothing was free at the return (review N1)', function (): void {
    [$request] = awayWithNothingFree('2027-01-05 04:00:00', '2028-01-10 04:00:00');
    $staff = Staff::query()->findOrFail($request->staff_id);
    $earned = LeaveLedgers::type(LeaveSystemKey::Earned);

    // Before the night run, then after it (the recount): neither is carried.
    app(AdjustLeaveBalance::class)->handle($staff, $earned, 3, 'Days owed from December', 2027);
    LeaveLedgers::runDaily();
    expect(pemaEarned($request, 2028))->toBe([0.0, 0.0, 12.0]);

    app(AdjustLeaveBalance::class)->handle($staff, $earned, 2, 'Two more days owed', 2027);
    expect(pemaEarned($request, 2027)[1])->toBe(0.0)
        ->and(pemaEarned($request, 2028))->toBe([0.0, 0.0, 12.0]);
});

it('carries nothing of days recorded late against a gap year, for someone away two years and back in January (review M9)', function (): void {
    // Granted 2027 and archived on 5 January 2027; back on 10 January 2029, inside the 30 days for 2028, a gap year.
    Carbon::setTestNow('2027-01-05 04:00:00');
    $staff = Staff::factory()->create(['joined_on' => '2020-06-01']);
    LeaveLedgers::grantNow();
    app(ArchiveStaff::class)->handle($staff);
    Carbon::setTestNow('2029-01-10 04:00:00');
    app(RestoreStaff::class)->handle($staff->refresh());
    LeaveLedgers::runDaily();
    $earned = LeaveLedgers::type(LeaveSystemKey::Earned);

    app(AdjustLeaveBalance::class)->handle($staff, $earned, 3, 'Days owed from December', 2028);
    expect(LeaveLedgers::balance($staff, $earned, 2028)->carriedOut)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2028)->lapsed)->toBe(3.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2029)->carriedForward)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2029)->balance)->toBe(12.0)
        // Each year they came back from or over is recorded, and the year they return to is not.
        ->and(LeaveReturn::query()->where('staff_id', $staff->id)->where('leave_type_id', $earned->id)->orderBy('leave_year')->pluck('leave_year')->all())->toBe([2027, 2028]);
});

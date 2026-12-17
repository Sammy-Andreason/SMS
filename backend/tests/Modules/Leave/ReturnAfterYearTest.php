<?php

declare(strict_types=1);

use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\RestoreStaff;
use App\Modules\People\Models\Staff;
use Illuminate\Support\Carbon;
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

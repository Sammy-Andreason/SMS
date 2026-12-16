<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\Contracts\StaffAway;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\Leave\Support\StaffAwayFromLeave;
use App\Modules\People\Models\Staff;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\StaffBoard;

/*
 * Whether a staff member is away on a day (plan D2, T35), the question Attendance's roll call asks through
 * Leave\Contracts\StaffAway: approved full-day leave covering the day, or the office's leave mark on it. On StaffBoard's
 * school: Karma's casual leave is approved for Wednesday 10 to Friday 12 March 2027; the clock is Wednesday 10 March,
 * 10:00 in Thimphu.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** Whether $staff is away on $day, asked in the board's school as Attendance asks it. */
function awayOn(StaffBoard $board, Staff $staff, string $day): bool
{
    return inSchool($board->leave->school, fn (): bool => app(StaffAway::class)->isAwayOn($staff->id, CarbonImmutable::parse($day)));
}

it('is away on a day of approved full-day leave and on an office leave mark', function (): void {
    $board = StaffBoard::school();
    $karma = $board->leave->karmaStaff;

    expect(app(StaffAway::class))->toBeInstanceOf(StaffAwayFromLeave::class)
        // Every day of the leave, today and the days still to come; not the days either side.
        ->and(awayOn($board, $karma, '2027-03-09'))->toBeFalse()
        ->and(awayOn($board, $karma, '2027-03-10'))->toBeTrue()
        ->and(awayOn($board, $karma, '2027-03-11'))->toBeTrue()
        ->and(awayOn($board, $karma, '2027-03-12'))->toBeTrue()
        ->and(awayOn($board, $karma, '2027-03-15'))->toBeFalse()
        // Karma's leave is no one else's.
        ->and(awayOn($board, $board->tshering, '2027-03-10'))->toBeFalse();

    // The office's leave mark, with no request behind it: today and a past day, and only those days.
    $board->mark($board->tshering, StaffDayStatus::Leave);
    $board->mark($board->tshering, StaffDayStatus::Leave, '2027-03-08');

    expect(awayOn($board, $board->tshering, '2027-03-10'))->toBeTrue()
        ->and(awayOn($board, $board->tshering, '2027-03-08'))->toBeTrue()
        ->and(awayOn($board, $board->tshering, '2027-03-09'))->toBeFalse()
        ->and(awayOn($board, $board->tshering, '2027-03-11'))->toBeFalse();

    // Another school's leave mark is never read from this one.
    $elsewhere = inSchool(School::factory()->create(), fn (): Staff => StaffAttendanceDay::factory()
        ->create(['date' => '2027-03-10', 'status' => StaffDayStatus::Leave, 'source' => StaffDaySource::Office])->staff);
    expect(awayOn($board, $elsewhere, '2027-03-10'))->toBeFalse();
});

it('is not away on waiting, rejected or half-day leave, or an absent mark', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;

    // Pema's request still waits; Deki's is turned down; Karma cancels one of her own.
    $leave->ask($leave->principal, ['from_date' => '2027-03-15', 'to_date' => '2027-03-17']);
    $leave->reject($leave->principal, $leave->ask($leave->admin, ['from_date' => '2027-03-22', 'to_date' => '2027-03-23']));
    $cancelled = $leave->ask($leave->karma, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24']);
    app(CancelLeave::class)->handle($cancelled);

    expect(awayOn($board, $leave->principalStaff, '2027-03-15'))->toBeFalse()
        ->and(awayOn($board, $leave->adminStaff, '2027-03-22'))->toBeFalse()
        ->and(awayOn($board, $leave->karmaStaff, '2027-03-24'))->toBeFalse();

    // Deki's half day today, approved today: the approval writes today's leave mark, and still she is not away.
    $half = $leave->approve($leave->principal, $leave->ask($leave->admin, ['from_date' => '2027-03-10', 'to_date' => '2027-03-10', 'half_day' => true]));
    $mark = inSchool($leave->school, fn (): StaffAttendanceDay => StaffAttendanceDay::query()->where('staff_id', $leave->adminStaff->id)->where('date', '2027-03-10')->sole());

    expect($half->half_day)->toBeTrue()
        ->and($mark->status)->toBe(StaffDayStatus::Leave)
        ->and($mark->source)->toBe(StaffDaySource::LeaveApproval)
        ->and(awayOn($board, $leave->adminStaff, '2027-03-10'))->toBeFalse();

    // The office marks Pema absent today: absent is not away.
    $board->mark($leave->principalStaff, StaffDayStatus::Absent);
    expect(awayOn($board, $leave->principalStaff, '2027-03-10'))->toBeFalse();
});

it('is not away on a day of approved leave when they came in after all', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;

    // Karma checks in today, inside her approved leave: the approval's leave mark becomes present (T32: present first).
    ActsInSchool::signedIn($leave->school, $leave->karma);
    app(CheckIn::class)->handle();

    expect(awayOn($board, $leave->karmaStaff, '2027-03-10'))->toBeFalse()
        ->and(awayOn($board, $leave->karmaStaff, '2027-03-11'))->toBeTrue();

    // The office marks Tshering on leave, then present: present wins over its own earlier mark too.
    $board->mark($board->tshering, StaffDayStatus::Leave);
    $board->mark($board->tshering, StaffDayStatus::Present);
    expect(awayOn($board, $board->tshering, '2027-03-10'))->toBeFalse();
});

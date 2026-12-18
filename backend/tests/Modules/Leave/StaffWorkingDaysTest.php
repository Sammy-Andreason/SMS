<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\Queries\StaffDayStatuses;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\WorkingDays;
use App\Modules\People\Models\Staff;
use App\Modules\School\ClosedFor;
use App\Modules\School\ClosureKind;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\StaffBoard;

/*
 * Staff working days (design 2026-12-18), on StaffBoard's school: academic year 2027 from 15 February to 15 December.
 * Karma Dorji is a facilitator who does not work during student breaks; Pema Choden (the principal), Deki Wangmo (the
 * school admin) and Tshering Wangdi (no role) do. A day is a working day for someone who works during breaks when it
 * is a school weekday outside every "everyone is off" closure; for the others when it is a school day.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

const NOT_WORKING = 'This is not a working day, so there is no attendance to mark.';
const NOT_COUNTED = 'These dates fall on a weekend, a holiday or a break you do not work. They are not counted as leave.';

/** A students-only break in $school from $first to $last. */
function studentBreak(School $school, string $first, string $last): void
{
    inSchool($school, fn () => SchoolClosure::factory()->create(['name' => 'Break', 'kind' => ClosureKind::Break, 'closed_for' => ClosedFor::Students, 'first_day' => $first, 'last_day' => $last]));
}

/** $user checks in now: the day's date and status, or the refusal's code. */
function workingCheckIn(StaffBoard $board, User $user): string
{
    ActsInSchool::signedIn($board->leave->school, $user);
    try {
        $day = app(CheckIn::class)->handle();
    } catch (Problem $e) {
        return $e->getStatusCode().' '.$e->problemCode.': '.__($e->problemCode, $e->replace);
    }

    return $day->date->toDateString().' '.$day->status->value;
}

/** The office marks $staff present on $day: null, or the refusal as "field: message". */
function workingMark(StaffBoard $board, Staff $staff, string $day): ?string
{
    try {
        $board->mark($staff, StaffDayStatus::Present, $day);
    } catch (FieldError $e) {
        return $e->field.': '.$e->message();
    }

    return null;
}

/**
 * $user asks for leave: the days it takes, or the refusal as "status code: detail".
 *
 * @param  array<string, mixed>  $input
 */
function workingAsk(StaffBoard $board, User $user, array $input): float|string
{
    try {
        return $board->leave->ask($user, $input)->days;
    } catch (Problem $e) {
        return $e->getStatusCode().' '.$e->problemCode.': '.__($e->problemCode, $e->replace);
    }
}

/** Sets $staff's "works during student breaks". */
function setWorksBreaks(School $school, Staff $staff, bool $works): void
{
    inSchool($school, fn () => Staff::query()->findOrFail($staff->id)->update(['works_during_breaks' => $works]));
}

/**
 * One person's days from $from to $to: day => [working day, status].
 *
 * @return array<string, array{bool, string|null}>
 */
function workingMonth(School $school, Staff $staff, string $from, string $to): array
{
    return inSchool($school, function () use ($staff, $from, $to): array {
        $days = [];
        foreach (app(StaffDayStatuses::class)->forStaff($staff->id, CarbonImmutable::parse($from), CarbonImmutable::parse($to)) as $day) {
            $days[$day['day']->toDateString()] = [$day['school_day'], $day['status']];
        }

        return $days;
    });
}

it('sets up the board\'s school as the default would: the facilitator off during breaks, the others on', function (): void {
    $board = StaffBoard::school();
    $works = fn (Staff $staff): bool => inSchool($board->leave->school, fn (): bool => Staff::query()->findOrFail($staff->id)->works_during_breaks);

    expect($works($board->leave->karmaStaff))->toBeFalse()
        ->and($works($board->leave->principalStaff))->toBeTrue()
        ->and($works($board->leave->adminStaff))->toBeTrue()
        ->and($works($board->tshering))->toBeTrue();
});

it('lets the office be marked, check in and ask for leave inside a students-only closure, and refuses a facilitator who does not work then', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    // Monday 22 to Friday 26 March: students away. Today is the Wednesday.
    studentBreak($leave->school, '2027-03-22', '2027-03-26');
    Carbon::setTestNow('2027-03-24 04:00:00');

    // Check-in.
    expect(workingCheckIn($board, $leave->admin))->toBe('2027-03-24 present')
        ->and(workingCheckIn($board, $leave->karma))->toBe('422 staff_attendance.not_a_school_day: '.NOT_WORKING);

    // The office's mark: the first and the last day of the break too.
    expect(workingMark($board, $board->tshering, '2027-03-24'))->toBeNull()
        ->and(workingMark($board, $board->tshering, '2027-03-22'))->toBeNull()
        ->and(workingMark($board, $leave->karmaStaff, '2027-03-24'))->toBe('day: '.NOT_WORKING)
        ->and(workingMark($board, $leave->karmaStaff, '2027-03-22'))->toBe('day: '.NOT_WORKING)
        // The Friday before the break is a school day for everyone.
        ->and(workingMark($board, $leave->karmaStaff, '2027-03-19'))->toBeNull();

    // Asking for leave, a half day included.
    expect(workingAsk($board, $leave->admin, ['from_date' => '2027-03-25', 'to_date' => '2027-03-25']))->toBe(1.0)
        ->and(workingAsk($board, $leave->admin, ['from_date' => '2027-03-26', 'to_date' => '2027-03-26', 'half_day' => true]))->toBe(0.5)
        ->and(workingAsk($board, $leave->karma, ['from_date' => '2027-03-25', 'to_date' => '2027-03-25']))->toBe('422 leave.request.no_school_day: '.NOT_COUNTED)
        // A calendar-day type may fall in the break, but a half day of it is still a single working day.
        ->and(workingAsk($board, $leave->karma, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-03-25', 'to_date' => '2027-03-25', 'half_day' => true]))
        ->toBe('422 leave.request.half_day_single_day: A half day must be a single working day.')
        ->and(workingAsk($board, $leave->admin, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-03-23', 'to_date' => '2027-03-23', 'half_day' => true]))->toBe(0.5);

    // The board for the day (StaffToday, which the principal's app reads too): those who work, and nobody else.
    expect(StaffBoard::names($board->on()))->toBe(['present' => ['Deki Wangmo', 'Tshering Wangdi'], 'on_leave' => [], 'absent' => [], 'not_marked' => ['Pema Choden']]);
});

it('lets nobody be marked, check in or ask for leave inside an everyone-is-off closure', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    ChildLeaves::holiday($leave->school, '2027-03-24');
    Carbon::setTestNow('2027-03-24 04:00:00');

    expect(workingCheckIn($board, $leave->admin))->toBe('422 staff_attendance.not_a_school_day: '.NOT_WORKING)
        ->and(workingCheckIn($board, $leave->karma))->toBe('422 staff_attendance.not_a_school_day: '.NOT_WORKING)
        ->and(workingMark($board, $board->tshering, '2027-03-24'))->toBe('day: '.NOT_WORKING)
        ->and(workingMark($board, $leave->karmaStaff, '2027-03-24'))->toBe('day: '.NOT_WORKING)
        ->and(workingAsk($board, $leave->admin, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24']))->toBe('422 leave.request.no_school_day: '.NOT_COUNTED)
        ->and(workingAsk($board, $leave->karma, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24']))->toBe('422 leave.request.no_school_day: '.NOT_COUNTED)
        ->and(workingAsk($board, $leave->admin, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-03-24', 'to_date' => '2027-03-24', 'half_day' => true]))
        ->toBe('422 leave.request.half_day_single_day: A half day must be a single working day.')
        ->and(StaffBoard::names($board->on()))->toBe(['present' => [], 'on_leave' => [], 'absent' => [], 'not_marked' => []])
        ->and(inSchool($leave->school, fn (): int => StaffAttendanceDay::query()->where('date', '2027-03-24')->count()))->toBe(0);
});

it('treats a weekday after the academic year\'s last day as a students-only closure', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    // The year ends on Wednesday 15 December 2027. Today is the Thursday.
    Carbon::setTestNow('2027-12-16 04:00:00');

    expect(workingCheckIn($board, $leave->admin))->toBe('2027-12-16 present')
        ->and(workingCheckIn($board, $leave->karma))->toBe('422 staff_attendance.not_a_school_day: '.NOT_WORKING)
        ->and(workingMark($board, $board->tshering, '2027-12-16'))->toBeNull()
        ->and(workingMark($board, $leave->karmaStaff, '2027-12-16'))->toBe('day: '.NOT_WORKING)
        // The last day of the year itself is everyone's.
        ->and(workingMark($board, $leave->karmaStaff, '2027-12-15'))->toBeNull()
        ->and(workingAsk($board, $leave->admin, ['from_date' => '2027-12-17', 'to_date' => '2027-12-17']))->toBe(1.0)
        ->and(workingAsk($board, $leave->karma, ['from_date' => '2027-12-17', 'to_date' => '2027-12-17']))->toBe('422 leave.request.no_school_day: '.NOT_COUNTED)
        ->and(StaffBoard::names($board->on()))->toBe(['present' => ['Deki Wangmo', 'Tshering Wangdi'], 'on_leave' => [], 'absent' => [], 'not_marked' => ['Pema Choden']]);

    // The weekend after it is nobody's.
    Carbon::setTestNow('2027-12-18 04:00:00');
    expect(workingCheckIn($board, $leave->admin))->toBe('422 staff_attendance.not_a_school_day: '.NOT_WORKING);
});

it('counts a break\'s weekdays in leave for someone who works during breaks, and none of them for the others', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    studentBreak($leave->school, '2027-03-22', '2027-03-26');

    // Friday 19 to Monday 29 March: the Friday, the five days of the break and the Monday; or the two school days.
    expect(workingAsk($board, $leave->admin, ['from_date' => '2027-03-19', 'to_date' => '2027-03-29']))->toBe(7.0)
        ->and(workingAsk($board, $leave->karma, ['from_date' => '2027-03-19', 'to_date' => '2027-03-29']))->toBe(2.0);

    // Wholly inside the break: five days, or nothing to ask for.
    expect(workingAsk($board, $leave->principal, ['from_date' => '2027-03-22', 'to_date' => '2027-03-26']))->toBe(5.0);
    setWorksBreaks($leave->school, $leave->principalStaff, false);
    expect(workingAsk($board, $leave->principal, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-03-22', 'to_date' => '2027-03-26']))->toBe('422 leave.request.no_school_day: '.NOT_COUNTED);

    // LeaveDays::count itself, for both counting rules.
    inSchool($leave->school, function () use ($leave): void {
        $count = fn (Staff $staff, LeaveCounting $counting, bool $halfDay = false): float => LeaveDays::count(
            LeaveType::factory()->make(['counting' => $counting]), CarbonImmutable::parse('2027-03-19'), CarbonImmutable::parse('2027-03-29'), $halfDay, app(WorkingDays::class), $staff->refresh(),
        );

        expect($count($leave->adminStaff, LeaveCounting::SchoolDays))->toBe(7.0)
            ->and($count($leave->karmaStaff, LeaveCounting::SchoolDays))->toBe(2.0)
            ->and($count($leave->adminStaff, LeaveCounting::CalendarDays))->toBe(11.0)
            ->and($count($leave->karmaStaff, LeaveCounting::CalendarDays))->toBe(11.0)
            ->and($count($leave->karmaStaff, LeaveCounting::SchoolDays, true))->toBe(0.5);
    });
});

it('behaves exactly as before inside the academic year for a school that changed nothing', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    // Closures made as they were before: a holiday and a break, neither saying who it is for.
    inSchool($leave->school, function (): void {
        SchoolClosure::factory()->create(['kind' => ClosureKind::Holiday, 'first_day' => '2027-03-09', 'last_day' => '2027-03-09']);
        SchoolClosure::factory()->create(['kind' => ClosureKind::Break, 'first_day' => '2027-03-22', 'last_day' => '2027-03-26']);
    });

    inSchool($leave->school, function () use ($board, $leave): void {
        $from = CarbonImmutable::parse('2027-02-15');
        $to = CarbonImmutable::parse('2027-12-15');
        $schoolDays = app(SchoolCalendar::class)->schoolDaysBetween($from, $to);
        $working = app(WorkingDays::class);

        foreach ([$leave->karmaStaff, $leave->principalStaff, $leave->adminStaff, $board->tshering] as $staff) {
            $staff = Staff::query()->findOrFail($staff->id);
            expect($working->between($staff, $from, $to))->toEqual($schoolDays)
                ->and($working->count($staff, $from, $to))->toBe(count($schoolDays))
                ->and($working->isWorkingDay($staff, CarbonImmutable::parse('2027-03-24')))->toBeFalse()
                ->and($working->isWorkingDay($staff, CarbonImmutable::parse('2027-03-09')))->toBeFalse()
                ->and($working->isWorkingDay($staff, CarbonImmutable::parse('2027-03-29')))->toBeTrue();
        }
    });

    // Inside the break nobody is marked, checks in or asks; across it only the school days count.
    Carbon::setTestNow('2027-03-24 04:00:00');
    expect(workingCheckIn($board, $leave->admin))->toBe('422 staff_attendance.not_a_school_day: '.NOT_WORKING)
        ->and(workingMark($board, $board->tshering, '2027-03-24'))->toBe('day: '.NOT_WORKING)
        ->and(workingAsk($board, $leave->admin, ['from_date' => '2027-03-22', 'to_date' => '2027-03-26']))->toBe('422 leave.request.no_school_day: '.NOT_COUNTED)
        ->and(workingAsk($board, $leave->admin, ['from_date' => '2027-03-19', 'to_date' => '2027-03-29']))->toBe(2.0)
        ->and(StaffBoard::names($board->on()))->toBe(['present' => [], 'on_leave' => [], 'absent' => [], 'not_marked' => []]);
});

it('never reads another school\'s closures or switches', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    // Another school: closed for everyone on the 24th, with a break of its own on the 25th, and one member of staff.
    $other = School::factory()->create();
    ChildLeaves::holiday($other, '2027-03-24');
    studentBreak($other, '2027-03-25', '2027-03-25');
    ActsInSchool::userWithRole($other, Role::Principal, 'other@example.com');
    $stranger = ActsInSchool::staffOf($other, 'other@example.com');
    // This school: a break on the 23rd.
    studentBreak($leave->school, '2027-03-23', '2027-03-23');

    Carbon::setTestNow('2027-03-25 04:00:00');
    ActsInSchool::signedIn($leave->school, $leave->admin);

    // The other school's holiday and break close nothing here: the 24th and 25th are school days for Karma.
    expect(workingMark($board, $leave->karmaStaff, '2027-03-24'))->toBeNull()
        ->and(workingMark($board, $leave->karmaStaff, '2027-03-25'))->toBeNull()
        ->and(workingMark($board, $leave->karmaStaff, '2027-03-23'))->toBe('day: '.NOT_WORKING);

    // Nobody of the other school is on this school's days, and their record cannot be marked from here.
    $onDay = inSchool($leave->school, fn (): array => array_keys(app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-23'))));
    expect($onDay)->not->toContain($stranger->id)->toHaveCount(4)
        ->and(inSchool($leave->school, fn (): array => app(StaffDayStatuses::class)->workingOn(CarbonImmutable::parse('2027-03-23'))))->not->toContain($stranger->id)->toHaveCount(3);

    // In the other school its own calendar holds: the holiday is nobody's day, its break is the principal's.
    inSchool($other, function () use ($stranger): void {
        $working = app(WorkingDays::class);
        expect($working->isWorkingDay($stranger, CarbonImmutable::parse('2027-03-24')))->toBeFalse()
            ->and($working->isWorkingDay($stranger, CarbonImmutable::parse('2027-03-25')))->toBeTrue()
            ->and($working->isWorkingDay($stranger, CarbonImmutable::parse('2027-03-23')))->toBeTrue();
    });
});

it('shows a person\'s month by their own working days', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    studentBreak($leave->school, '2027-03-22', '2027-03-23');
    ChildLeaves::holiday($leave->school, '2027-03-24');
    Carbon::setTestNow('2027-03-25 04:00:00');
    $board->mark($leave->adminStaff, StaffDayStatus::Present, '2027-03-22');

    // Deki works the break: not marked on the 23rd. Karma does not: no status. The holiday is nobody's.
    expect(workingMonth($leave->school, $leave->adminStaff, '2027-03-19', '2027-03-26'))->toBe([
        '2027-03-19' => [true, 'not_marked'], '2027-03-20' => [false, null], '2027-03-21' => [false, null],
        '2027-03-22' => [true, 'present'], '2027-03-23' => [true, 'not_marked'], '2027-03-24' => [false, null],
        '2027-03-25' => [true, 'not_marked'], '2027-03-26' => [true, null],
    ])->and(workingMonth($leave->school, $leave->karmaStaff, '2027-03-19', '2027-03-26'))->toBe([
        '2027-03-19' => [true, 'not_marked'], '2027-03-20' => [false, null], '2027-03-21' => [false, null],
        '2027-03-22' => [false, null], '2027-03-23' => [false, null], '2027-03-24' => [false, null],
        '2027-03-25' => [true, 'not_marked'], '2027-03-26' => [true, null],
    ]);

    // The counts follow: Deki's four days against Karma's two.
    $counts = fn (Staff $staff): array => inSchool($leave->school, function () use ($staff): array {
        $statuses = app(StaffDayStatuses::class);

        return $statuses->counts($statuses->forStaff($staff->id, CarbonImmutable::parse('2027-03-19'), CarbonImmutable::parse('2027-03-26')));
    });
    expect($counts($leave->adminStaff))->toBe(['present' => 1, 'leave' => 0, 'absent' => 0, 'not_marked' => 3])
        ->and($counts($leave->karmaStaff))->toBe(['present' => 0, 'leave' => 0, 'absent' => 0, 'not_marked' => 2]);
});

it('applies a change of the switch from the day it is changed, and keeps the days already recorded', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    studentBreak($leave->school, '2027-03-22', '2027-03-26');
    Carbon::setTestNow('2027-03-24 04:00:00');
    $board->mark($leave->adminStaff, StaffDayStatus::Present, '2027-03-22');

    setWorksBreaks($leave->school, $leave->adminStaff, false);

    // The recorded day stays as it is; the other days of the break are no longer hers, and cannot be marked.
    expect(workingMonth($leave->school, $leave->adminStaff, '2027-03-22', '2027-03-24'))
        ->toBe(['2027-03-22' => [false, 'present'], '2027-03-23' => [false, null], '2027-03-24' => [false, null]])
        ->and(workingMark($board, $leave->adminStaff, '2027-03-23'))->toBe('day: '.NOT_WORKING)
        ->and(workingCheckIn($board, $leave->admin))->toBe('422 staff_attendance.not_a_school_day: '.NOT_WORKING)
        ->and(StaffBoard::names($board->on('2027-03-22')))->toBe(['present' => ['Deki Wangmo'], 'on_leave' => [], 'absent' => [], 'not_marked' => ['Pema Choden', 'Tshering Wangdi']]);

    // And the other way: Karma switched on works the break from now.
    setWorksBreaks($leave->school, $leave->karmaStaff, true);
    expect(workingCheckIn($board, $leave->karma))->toBe('2027-03-24 present')
        ->and(workingMark($board, $leave->karmaStaff, '2027-03-23'))->toBeNull();
});

it('reads the switch from the staff row it locks, so a check-in sees a change made a moment before', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    studentBreak($leave->school, '2027-03-22', '2027-03-26');
    Carbon::setTestNow('2027-03-24 04:00:00');

    // The mark is given a stale model that still says yes: the locked row, which says no, decides.
    $stale = inSchool($leave->school, fn (): Staff => Staff::query()->findOrFail($board->tshering->id));
    setWorksBreaks($leave->school, $board->tshering, false);
    expect($stale->works_during_breaks)->toBeTrue()
        ->and(workingMark($board, $stale, '2027-03-24'))->toBe('day: '.NOT_WORKING);
});

it('marks today as leave when leave is approved on a working day of that person, and not otherwise', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    studentBreak($leave->school, '2027-03-22', '2027-03-26');
    Carbon::setTestNow('2027-03-19 04:00:00');
    $deki = $leave->ask($leave->admin, ['from_date' => '2027-03-22', 'to_date' => '2027-03-24']);
    // Calendar-day leave may cover a break the person does not work.
    $karma = $leave->ask($leave->karma, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-03-22', 'to_date' => '2027-03-29']);

    Carbon::setTestNow('2027-03-24 04:00:00');
    $leave->approve($leave->principal, $deki);
    $leave->approve($leave->principal, $karma);

    $rows = fn (Staff $staff): array => inSchool($leave->school, fn (): array => StaffAttendanceDay::query()->where('staff_id', $staff->id)->where('date', '2027-03-24')->get()
        ->map(fn (StaffAttendanceDay $day): string => $day->status->value.' '.$day->source->value)->all());
    expect($rows($leave->adminStaff))->toBe(['leave leave_approval'])
        ->and($rows($leave->karmaStaff))->toBe([])
        // On the board Deki is on leave; Karma, whose day it is not, is nowhere.
        ->and(StaffBoard::names($board->on()))->toBe(['present' => [], 'on_leave' => ['Deki Wangmo'], 'absent' => [], 'not_marked' => ['Pema Choden', 'Tshering Wangdi']]);
});

it('lists who works on a day: not archived, joined by then, and the day one of theirs', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    studentBreak($leave->school, '2027-03-22', '2027-03-26');
    ChildLeaves::holiday($leave->school, '2027-03-30');
    $workingOn = fn (string $day): array => inSchool($leave->school, fn (): array => app(StaffDayStatuses::class)->workingOn(CarbonImmutable::parse($day)));
    $ids = fn (Staff ...$staff): array => array_map(fn (Staff $one): string => $one->id, $staff);
    $sorted = function (array $list): array {
        sort($list);

        return $list;
    };

    // A school day: everyone. A students-away day: those who work during breaks. A weekend, a holiday: nobody.
    expect($sorted($workingOn('2027-03-19')))->toBe($sorted($ids($leave->karmaStaff, $leave->principalStaff, $leave->adminStaff, $board->tshering)))
        ->and($sorted($workingOn('2027-03-24')))->toBe($sorted($ids($leave->principalStaff, $leave->adminStaff, $board->tshering)))
        ->and($workingOn('2027-03-27'))->toBe([])
        ->and($workingOn('2027-03-30'))->toBe([]);

    // Someone who joins on the 24th works from the 24th; someone archived works no day.
    inSchool($leave->school, function () use ($board, $leave): void {
        Staff::query()->findOrFail($board->tshering->id)->update(['joined_on' => '2027-03-24']);
        Staff::query()->findOrFail($leave->principalStaff->id)->update(['archived_at' => now()]);
    });
    expect($workingOn('2027-03-23'))->toBe($ids($leave->adminStaff))
        ->and($sorted($workingOn('2027-03-24')))->toBe($sorted($ids($leave->adminStaff, $board->tshering)));
});

it('decides a whole day\'s board with one read of each calendar', function (): void {
    $board = StaffBoard::school();
    $leave = $board->leave;
    studentBreak($leave->school, '2027-03-22', '2027-03-26');
    Carbon::setTestNow('2027-03-24 04:00:00');

    inSchool($leave->school, function (): void {
        $statuses = app(StaffDayStatuses::class);
        $reads = ['school_closures' => 0, 'academic_years' => 0, '"staff"' => 0];
        DB::listen(function (QueryExecuted $query) use (&$reads): void {
            foreach (array_keys($reads) as $table) {
                if (str_contains($query->sql, 'from '.(str_starts_with($table, '"') ? $table : '"'.$table.'"'))) {
                    $reads[$table]++;
                }
            }
        });

        $statuses->forDay(CarbonImmutable::parse('2027-03-24'));

        // The student calendar and the staff calendar each read the closures once; the staff are read once.
        expect($reads)->toBe(['school_closures' => 2, 'academic_years' => 1, '"staff"' => 1]);
    });
});

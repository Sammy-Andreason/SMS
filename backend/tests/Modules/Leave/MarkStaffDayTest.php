<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\MarkStaffDay;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\MissingSchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\LeaveLedgers;
use Tests\Support\StaffBoard;

/*
 * The office marks a staff member's day (plan D1, staff.attendance.mark): present, absent or on leave, for today or
 * an earlier school day, written as the office's and audited. It keeps a check-in time (T34) and never touches the
 * leave ledger. The clock is Wednesday 10 March 2027, 10:00 in Thimphu.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * $board's day rows of $staffId, by date: status, source, marked by, checked in at (UTC).
 *
 * @return array<string, array{string, string, string|null, string|null}>
 */
function boardRows(StaffBoard $board, string $staffId): array
{
    return inSchool($board->leave->school, fn (): array => StaffAttendanceDay::query()->where('staff_id', $staffId)->orderBy('date')->get()
        ->mapWithKeys(fn (StaffAttendanceDay $row): array => [$row->date->toDateString() => [$row->status->value, $row->source->value, $row->marked_by_user_id, $row->checked_in_at?->toIso8601ZuluString()]])
        ->all());
}

/** The field error $act throws: its field and message. */
function markRefusal(Closure $act): string
{
    try {
        $act();
    } catch (FieldError $e) {
        return $e->field.': '.$e->message();
    }

    throw new LogicException('Nothing was refused.');
}

it('marks present, absent or leave for today and a past school day, shown as by the office and audited', function (): void {
    $board = StaffBoard::school();
    $deki = $board->leave->admin->id;
    $tshering = $board->tshering;

    $today = $board->mark($tshering, StaffDayStatus::Absent);
    expect($today->status)->toBe(StaffDayStatus::Absent)
        ->and($today->source)->toBe(StaffDaySource::Office);
    $board->mark($tshering, StaffDayStatus::Present, '2027-03-09');
    $board->mark($tshering, StaffDayStatus::Leave, '2027-03-08');

    expect(boardRows($board, $tshering->id))->toBe([
        '2027-03-08' => ['leave', 'office', $deki, null],
        '2027-03-09' => ['present', 'office', $deki, null],
        '2027-03-10' => ['absent', 'office', $deki, null],
    ]);

    // Marked again the same day: the one row changes, by whoever marked it last.
    $board->mark($tshering, StaffDayStatus::Leave);
    ActsInSchool::signedIn($board->leave->school, $board->leave->principal);
    app(MarkStaffDay::class)->handle($tshering, CarbonImmutable::parse('2027-03-10'), StaffDayStatus::Present);
    expect(boardRows($board, $tshering->id)['2027-03-10'])->toBe(['present', 'office', $board->leave->principal->id, null]);

    // The board: present, marked by the office, no time in; an office leave mark names no leave type.
    $board->mark($board->leave->principalStaff, StaffDayStatus::Leave);
    $view = $board->on();
    $present = collect($view->present)->firstWhere('name', 'Tshering Wangdi');
    $onLeave = collect($view->onLeave)->firstWhere('name', 'Pema Choden');
    expect($present?->markedByOffice)->toBeTrue()
        ->and($present?->checkedInAt)->toBeNull()
        ->and($onLeave?->markedByOffice)->toBeTrue()
        ->and($onLeave?->leaveTypeName)->toBeNull()
        ->and($onLeave?->leaveUntil)->toBeNull()
        ->and($board->on('2027-03-08')->onLeave[0]->name)->toBe('Tshering Wangdi');

    // Every mark is audited, as the one who marked it.
    $audit = inSchool($board->leave->school, fn (): array => dbRows(
        "select action, actor_user_id from audit_events where subject_type = 'leave.staff_day' and subject_id in (select id from staff_attendance_days where staff_id = ?) order by created_at, id",
        [$tshering->id],
    ));
    expect(array_column($audit, 'action'))->toBe(['leave.staff_day.created', 'leave.staff_day.created', 'leave.staff_day.created', 'leave.staff_day.updated', 'leave.staff_day.updated'])
        ->and(array_column($audit, 'actor_user_id'))->toBe([$deki, $deki, $deki, $deki, $board->leave->principal->id]);
});

it('refuses a future day and a non-school day', function (): void {
    $board = StaffBoard::school();
    ChildLeaves::holiday($board->leave->school, '2027-03-09');
    $tshering = $board->tshering;
    $mark = fn (string $day) => fn () => $board->mark($tshering, StaffDayStatus::Present, $day);

    // 19:00 UTC on Wednesday 10 March is already Thursday 11 March in Thimphu: that is today, Friday is not.
    Carbon::setTestNow('2027-03-10 19:00:00');
    expect(markRefusal($mark('2027-03-12')))->toBe('day: Choose today or an earlier day.')
        ->and(markRefusal($mark('2027-03-13')))->toBe('day: Choose today or an earlier day.')
        ->and(markRefusal($mark('2027-03-06')))->toBe('day: This is not a school day, so there is no attendance to mark.')
        ->and(markRefusal($mark('2027-03-09')))->toBe('day: This is not a school day, so there is no attendance to mark.')
        ->and(markRefusal($mark('2027-02-01')))->toBe('day: This is not a school day, so there is no attendance to mark.');
    expect(boardRows($board, $tshering->id))->toBe([]);

    $board->mark($tshering, StaffDayStatus::Present, '2027-03-11');
    $board->mark($tshering, StaffDayStatus::Absent, '2027-03-10');
    expect(array_keys(boardRows($board, $tshering->id)))->toBe(['2027-03-10', '2027-03-11']);

    // Just before midnight in Thimphu (17:59 UTC), Thursday is still tomorrow.
    Carbon::setTestNow('2027-03-10 17:59:59');
    expect(markRefusal($mark('2027-03-11')))->toBe('day: Choose today or an earlier day.');
});

it('refuses someone without staff.attendance.mark, and runs only in a school', function (): void {
    $board = StaffBoard::school();
    $tshering = $board->tshering;
    $today = CarbonImmutable::parse('2027-03-10');

    ActsInSchool::signedIn($board->leave->school, $board->leave->karma);
    expect(fn () => app(MarkStaffDay::class)->handle($tshering, $today, StaffDayStatus::Present))->toThrow(AuthorizationException::class);
    ActsInSchool::asSupport($board->leave->school);
    expect(fn () => app(MarkStaffDay::class)->handle($tshering, $today, StaffDayStatus::Present))->toThrow(AuthorizationException::class);

    // With no school, before anything else (not even a future day is looked at).
    ActsInSchool::none();
    expect(fn () => app(MarkStaffDay::class)->handle($tshering, $today->addYear(), StaffDayStatus::Present))->toThrow(MissingSchoolContext::class);

    expect(boardRows($board, $tshering->id))->toBe([]);
});

it('keeps the check-in time when the office overwrites a check-in', function (): void {
    $board = StaffBoard::school();
    $deki = $board->leave->adminStaff;
    $board->dekiChecksInAt0752();

    $board->mark($deki, StaffDayStatus::Absent);
    expect(boardRows($board, $deki->id))->toBe(['2027-03-10' => ['absent', 'office', $board->leave->admin->id, '2027-03-10T01:52:00Z']])
        ->and(StaffBoard::names($board->on())['absent'])->toBe(['Deki Wangmo']);

    // Put back to present by the office: present again, with the time she came in, and shown as the office's.
    $board->mark($deki, StaffDayStatus::Present);
    $row = $board->on()->present[0];
    expect($row->name)->toBe('Deki Wangmo')
        ->and($row->checkedInAt?->toIso8601ZuluString())->toBe('2027-03-10T01:52:00Z')
        ->and($row->markedByOffice)->toBeTrue();
});

it('never writes a ledger line', function (): void {
    $board = StaffBoard::school();
    $karma = $board->leave->karmaStaff;
    $lines = fn (): int => inSchool($board->leave->school, fn (): int => LeaveLedgerLine::query()->count());
    $before = $lines();
    $balance = inSchool($board->leave->school, fn (): float => LeaveLedgers::balance($karma, LeaveSystemKey::Casual, 2027)->balance);

    // On a day of his approved leave and on a day without it, each status.
    foreach (['2027-03-08', '2027-03-10'] as $day) {
        foreach (StaffDayStatus::cases() as $status) {
            $board->mark($karma, $status, $day);
            $board->mark($board->tshering, $status, $day);
        }
    }

    expect($lines())->toBe($before)
        ->and(inSchool($board->leave->school, fn (): float => LeaveLedgers::balance($karma, LeaveSystemKey::Casual, 2027)->balance))->toBe($balance);
});

it('refuses an archived staff member, and a day before someone joined (T192, T210)', function (): void {
    $board = StaffBoard::school();
    $tshering = $board->tshering;
    $pema = $board->leave->principalStaff;
    inSchool($board->leave->school, function () use ($tshering, $pema): void {
        Staff::query()->whereKey($tshering->id)->update(['archived_at' => now()]);
        Staff::query()->whereKey($pema->id)->update(['joined_on' => '2027-03-09']);
    });

    // Archived: refused today and on any earlier day, whatever the model passed in says.
    expect(markRefusal(fn () => $board->mark($tshering, StaffDayStatus::Present)))->toBe('staff: This staff member is archived, so their days cannot be marked.')
        ->and(markRefusal(fn () => $board->mark($tshering, StaffDayStatus::Absent, '2027-03-08')))->toBe('staff: This staff member is archived, so their days cannot be marked.');

    // Joined on Tuesday 9 March: Monday is refused, the day they joined and after are marked.
    expect(markRefusal(fn () => $board->mark($pema, StaffDayStatus::Absent, '2027-03-08')))->toBe('staff: This is before they joined the school, so there is no day to mark.');
    $board->mark($pema, StaffDayStatus::Present, '2027-03-09');
    $board->mark($pema, StaffDayStatus::Absent);

    expect(boardRows($board, $tshering->id))->toBe([])
        ->and(array_keys(boardRows($board, $pema->id)))->toBe(['2027-03-09', '2027-03-10']);
});

<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\Contracts\StaffTodayRow;
use App\Modules\Leave\Contracts\StaffTodayView;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\Leave\Support\StaffTodayFromDays;
use App\Modules\People\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\StaffBoard;

/*
 * Staff today (plan D1), the board part 3's principal app reads through Leave\Contracts\StaffToday: who is present
 * (with the time they came in), on leave (with the type and last day), absent and not marked yet, on one day. The
 * clock is Wednesday 10 March 2027, 10:00 in Thimphu.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('sorts staff into present with times, on leave with type and last day, absent and not marked', function (): void {
    $board = StaffBoard::school();
    $board->dekiChecksInAt0752();
    $board->mark($board->leave->principalStaff, StaffDayStatus::Absent);

    expect(app(StaffToday::class))->toBeInstanceOf(StaffTodayFromDays::class);
    $view = $board->on();

    expect(StaffBoard::names($view))->toBe([
        'present' => ['Deki Wangmo'],
        'on_leave' => ['Karma Dorji'],
        'absent' => ['Pema Choden'],
        'not_marked' => ['Tshering Wangdi'],
    ])->and($view->counts())->toBe(['present' => 1, 'on_leave' => 1, 'absent' => 1, 'not_marked' => 1]);

    // Deki: in at 07:52 Thimphu (01:52 UTC), the position in force that day (not April's).
    $deki = $view->present[0];
    expect($deki->staffId)->toBe($board->leave->adminStaff->id)
        ->and($deki->position)->toBe('School administrator')
        ->and($deki->checkedInAt?->toIso8601ZuluString())->toBe('2027-03-10T01:52:00Z')
        ->and($deki->markedByOffice)->toBeFalse()
        ->and($deki->leaveTypeName)->toBeNull()
        ->and($deki->leaveUntil)->toBeNull();

    // Karma: the approved request's type and last day.
    $karma = $view->onLeave[0];
    expect($karma->staffId)->toBe($board->leave->karmaStaff->id)
        ->and($karma->position)->toBeNull()
        ->and($karma->checkedInAt)->toBeNull()
        ->and($karma->markedByOffice)->toBeFalse()
        ->and($karma->leaveTypeName)->toBe('Casual leave')
        ->and($karma->leaveUntil?->toDateString())->toBe('2027-03-12');

    // Pema: the office's absent mark.
    $pema = $view->absent[0];
    expect($pema->markedByOffice)->toBeTrue()
        ->and($pema->checkedInAt)->toBeNull()
        ->and($pema->leaveTypeName)->toBeNull();

    // A past day (Tuesday 9 March) is read as it was: nobody came in, and Karma's leave had not begun.
    $before = $board->on('2027-03-09');
    expect(StaffBoard::names($before))->toBe([
        'present' => [],
        'on_leave' => [],
        'absent' => [],
        'not_marked' => ['Deki Wangmo', 'Karma Dorji', 'Pema Choden', 'Tshering Wangdi'],
    ]);

    // Each list is by name: two present come back in name order, whoever came in first.
    $board->mark($board->tshering, StaffDayStatus::Present);
    $board->mark($board->leave->principalStaff, StaffDayStatus::Present);
    expect(StaffBoard::names($board->on())['present'])->toBe(['Deki Wangmo', 'Pema Choden', 'Tshering Wangdi']);

    // On Monday 5 April, Deki's position is April's.
    Carbon::setTestNow('2027-04-05 04:00:00');
    $april = $board->on();
    expect($april->notMarked[0]->name)->toBe('Deki Wangmo')
        ->and($april->notMarked[0]->position)->toBe('Vice principal');
});

it('keeps someone checked in on a day of approved leave in present', function (): void {
    $board = StaffBoard::school();
    ActsInSchool::signedIn($board->leave->school, $board->leave->karma);
    app(CheckIn::class)->handle();

    $view = $board->on();
    expect(StaffBoard::names($view)['present'])->toBe(['Karma Dorji'])
        ->and(StaffBoard::names($view)['on_leave'])->toBe([])
        ->and($view->present[0]->checkedInAt?->toIso8601ZuluString())->toBe('2027-03-10T04:00:00Z')
        ->and($view->present[0]->leaveTypeName)->toBeNull()
        ->and($view->present[0]->leaveUntil)->toBeNull();

    // An office absent row on his leave (refused by MarkStaffDay since T216, so written straight here, as one made
    // before it) shows his approved leave.
    inSchool($board->leave->school, fn () => StaffAttendanceDay::query()->where('staff_id', $board->leave->karmaStaff->id)->sole()
        ->update(['status' => StaffDayStatus::Absent, 'source' => StaffDaySource::Office, 'marked_by_user_id' => $board->leave->admin->id]));
    $view = $board->on();
    expect(StaffBoard::names($view)['on_leave'])->toBe(['Karma Dorji'])
        ->and($view->onLeave[0]->leaveTypeName)->toBe('Casual leave')
        ->and($view->onLeave[0]->markedByOffice)->toBeFalse();
});

it('builds StaffTodayView with only part 3\'s three named arguments', function (): void {
    // T45: part 3 builds the view with its three lists by name; the absent list is a trailing default.
    $row = new StaffTodayRow(
        staffId: '019b0000-0000-7000-8000-000000000001',
        name: 'Karma Dorji',
        position: 'Facilitator',
        checkedInAt: null,
        markedByOffice: false,
        leaveTypeName: 'Casual leave',
        leaveUntil: CarbonImmutable::parse('2027-03-12'),
    );
    $present = new StaffTodayRow('019b0000-0000-7000-8000-000000000002', 'Deki Wangmo', null, CarbonImmutable::parse('2027-03-10 01:52:00'), true, null, null);
    $view = new StaffTodayView(present: [$present], onLeave: [$row], notMarked: []);

    expect($view->absent)->toBe([])
        ->and($view->onLeave)->toBe([$row])
        ->and($view->counts())->toBe(['present' => 1, 'on_leave' => 1, 'absent' => 0, 'not_marked' => 0])
        ->and((new StaffTodayView([], [], [$row, $present], [$row]))->counts())->toBe(['present' => 0, 'on_leave' => 0, 'absent' => 1, 'not_marked' => 2]);
});

it('shows approved leave as on leave without any mark row', function (): void {
    $board = StaffBoard::school();

    // Approved on 1 March, before it began: no day of it has a row, and the board still shows it, on each school day.
    expect(inSchool($board->leave->school, fn (): int => StaffAttendanceDay::query()->where('staff_id', $board->leave->karmaStaff->id)->count()))->toBe(0);

    foreach (['2027-03-10', '2027-03-11', '2027-03-12'] as $day) {
        Carbon::setTestNow($day.' 04:00:00');
        $view = $board->on();
        expect(StaffBoard::names($view)['on_leave'])->toBe(['Karma Dorji'])
            ->and($view->onLeave[0]->leaveTypeName)->toBe('Casual leave')
            ->and($view->onLeave[0]->leaveUntil?->toDateString())->toBe('2027-03-12');
    }

    // The Monday after, the leave is over: he is not marked yet.
    Carbon::setTestNow('2027-03-15 04:00:00');
    expect(StaffBoard::names($board->on())['not_marked'])->toContain('Karma Dorji');
});

it('lists nobody as not marked on a weekend', function (): void {
    $board = StaffBoard::school();
    Carbon::setTestNow('2027-03-13 04:00:00');

    // Saturday 13 March: nobody is expected, and his approved leave (school days only) shows nothing either.
    $view = $board->on();
    expect(StaffBoard::names($view))->toBe(['present' => [], 'on_leave' => [], 'absent' => [], 'not_marked' => []])
        ->and($view->counts())->toBe(['present' => 0, 'on_leave' => 0, 'absent' => 0, 'not_marked' => 0]);

    // A day still to come is not "not marked" either.
    Carbon::setTestNow('2027-03-10 04:00:00');
    expect(StaffBoard::names($board->on('2027-03-11'))['not_marked'])->toBe([]);
});

it('leaves out archived staff and those who join later', function (): void {
    $board = StaffBoard::school();
    inSchool($board->leave->school, function (): void {
        Staff::factory()->create(['name' => 'Archived Person', 'archived_at' => '2027-03-01 00:00:00']);
        Staff::factory()->create(['name' => 'Joins Tomorrow', 'joined_on' => '2027-03-11']);
        Staff::factory()->create(['name' => 'Joined Today', 'joined_on' => '2027-03-10']);
    });

    // Karma is on leave; the others are not marked, by name. Tomorrow's joiner is listed tomorrow.
    expect(StaffBoard::names($board->on())['not_marked'])->toBe(['Deki Wangmo', 'Joined Today', 'Pema Choden', 'Tshering Wangdi']);
    Carbon::setTestNow('2027-03-11 04:00:00');
    expect(StaffBoard::names($board->on())['not_marked'])->toBe(['Deki Wangmo', 'Joined Today', 'Joins Tomorrow', 'Pema Choden', 'Tshering Wangdi']);
});

it('lists someone with a row on a holiday after passing over those without one (Phase D mutant, StaffTodayFromDays)', function (): void {
    $board = StaffBoard::school();
    ChildLeaves::holiday($board->leave->school, '2027-03-09');
    // Deki, Karma and Pema sort before Tshering and have no status on the holiday; Tshering has a row from before it was one.
    inSchool($board->leave->school, fn () => StaffAttendanceDay::factory()->create([
        'staff_id' => $board->tshering->id, 'date' => '2027-03-09', 'status' => StaffDayStatus::Present, 'source' => StaffDaySource::Office, 'marked_by_user_id' => $board->leave->admin->id,
    ]));

    expect(StaffBoard::names($board->on('2027-03-09')))->toBe(['present' => ['Tshering Wangdi'], 'on_leave' => [], 'absent' => [], 'not_marked' => []]);
});

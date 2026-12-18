<?php

declare(strict_types=1);

use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\Livewire\Balances\Index as LeaveBalances;
use App\Modules\Leave\Livewire\Balances\Staff as LeaveStaffBalances;
use App\Modules\Leave\Livewire\StaffAttendance\Index;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Staff;
use App\Modules\School\ClosedFor;
use App\Modules\School\ClosureKind;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Ui\HomeCards;
use App\Platform\Ui\Livewire\SchoolHome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\StaffBoard;

/*
 * The office's staff attendance screen and the "Staff today" home card (plan D1). The clock is Wednesday 10 March
 * 2027, 10:00 in Thimphu: Deki came in at 07:52, Karma is on casual leave until Friday 12 March, Pema and Tshering
 * are not marked yet.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The "Staff today" card $user's home shows, as title => [label => [count, url]], or null when it shows none.
 *
 * @return array<string, array{int, string}>|null
 */
function staffTodayCard(StaffBoard $board, User $user): ?array
{
    $access = ActsInSchool::signedIn($board->leave->school, $user);
    foreach (app(HomeCards::class)->for($access) as $card) {
        if ($card['title'] === 'Staff today') {
            $items = [];
            foreach ($card['items'] as $item) {
                $items[$item['label']] = [$item['count'], $item['url']];
            }

            return $items;
        }
    }

    return null;
}

/** The words the "Staff today" card on $user's home shows instead of counts, or null when none (or no card). */
function staffTodayNote(StaffBoard $board, User $user): ?string
{
    $access = ActsInSchool::signedIn($board->leave->school, $user);
    foreach (app(HomeCards::class)->for($access) as $card) {
        if ($card['title'] === 'Staff today') {
            return $card['note'];
        }
    }

    return null;
}

it('shows the home card counts to the principal and the school admin, not to a facilitator', function (): void {
    $board = StaffBoard::school();
    $board->dekiChecksInAt0752();
    $board->mark($board->tshering, StaffDayStatus::Absent);
    $url = route('leave.staff_attendance', ['school' => $board->leave->school]);
    $expected = [
        'Present' => [1, $url],
        'On leave' => [1, $url],
        'Absent' => [1, $url],
        'Not marked yet' => [1, $url],
    ];

    expect(staffTodayCard($board, $board->leave->principal))->toBe($expected)
        ->and(staffTodayCard($board, $board->leave->admin))->toBe($expected)
        ->and(staffTodayCard($board, $board->leave->karma))->toBeNull();

    // On the school home itself, for the principal; never for the facilitator.
    ActsInSchool::signedIn($board->leave->school, $board->leave->principal);
    Livewire::test(SchoolHome::class)->assertOk()->assertSee('Staff today')->assertSee('Not marked yet');
    ActsInSchool::signedIn($board->leave->school, $board->leave->karma);
    Livewire::test(SchoolHome::class)->assertOk()->assertDontSee('Staff today');

    // A weekend: no counts, but plain words (browser test I3).
    Carbon::setTestNow('2027-03-13 04:00:00');
    expect(staffTodayCard($board, $board->leave->principal))->toBe([]);
});

it('says plainly on the home card when today is not a school day, with no counts (browser test I3)', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;
    $note = fn (string $date): string => __('staff_attendance.home.not_a_school_day', ['date' => $date]);

    // A school day: counts, no words.
    expect(staffTodayNote($board, $board->leave->principal))->toBeNull();

    // A weekend and a holiday. (A weekday outside the academic year is a working day for the office since the staff
    // working calendar, design 2026-12-18: the students-away tests below.)
    Carbon::setTestNow('2027-03-13 04:00:00');
    expect(staffTodayNote($board, $board->leave->principal))->toBe($note('13 Mar'))
        ->and(staffTodayCard($board, $board->leave->principal))->toBe([]);
    ChildLeaves::holiday($school, '2027-03-09');
    Carbon::setTestNow('2027-03-09 04:00:00');
    expect(staffTodayNote($board, $board->leave->principal))->toBe($note('9 Mar'))
        ->and(staffTodayNote($board, $board->leave->admin))->toBe($note('9 Mar'));

    // On the home itself: the words, no "Not marked yet" count; still never for a facilitator.
    ActsInSchool::signedIn($school, $board->leave->principal);
    Livewire::test(SchoolHome::class)->assertOk()->assertSee('Staff today')->assertSee($note('9 Mar'))->assertDontSee('Not marked yet');
    ActsInSchool::signedIn($school, $board->leave->karma);
    Livewire::test(SchoolHome::class)->assertOk()->assertDontSee('Staff today')->assertDontSee($note('9 Mar'));
});

it('says plainly on the board when the day is not a school day, with no groups or counts (browser test I3)', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;
    ChildLeaves::holiday($school, '2027-03-09');
    ActsInSchool::signedIn($school, $board->leave->admin);
    $note = fn (string $date): string => __('staff_attendance.board.not_a_school_day', ['date' => $date]);

    // A school day: the four groups, no words.
    Livewire::test(Index::class)->assertSee('Not marked yet (3)')->assertDontSee($note('10 Mar'));

    // A weekend and a holiday: the words, no group and no count. (A weekday before the academic year is a working day
    // for the office since the staff working calendar: the students-away test below.)
    foreach (['2027-03-06' => '6 Mar', '2027-03-09' => '9 Mar'] as $day => $shown) {
        Livewire::withQueryParams(['day' => $day])->test(Index::class)
            ->assertSee($note($shown))
            ->assertDontSee('Not marked yet')->assertDontSee('Present (')->assertDontSee('Absent (')->assertDontSee('On leave (');
    }

    // A row from before the day stopped being a school day still shows, with the words and without buttons.
    inSchool($school, fn () => StaffAttendanceDay::factory()->create(['staff_id' => $board->tshering->id, 'date' => '2027-03-06', 'status' => StaffDayStatus::Absent]));
    Livewire::withQueryParams(['day' => '2027-03-06'])->test(Index::class)
        ->assertSee($note('6 Mar'))->assertSeeInOrder(['Absent (1)', 'Tshering Wangdi'])->assertDontSeeHtml('wire:click="mark(');
});

it('marks from the screen and refuses marking to someone with view only', function (): void {
    $board = StaffBoard::school();
    $board->dekiChecksInAt0752();
    $school = $board->leave->school;

    // The board's four groups, with their counts and what each row says.
    ActsInSchool::signedIn($school, $board->leave->admin);
    $page = Livewire::test(Index::class);
    $page->assertOk()
        ->assertSeeInOrder(['Not marked yet (2)', 'Pema Choden', 'Tshering Wangdi', 'Absent (0)', 'On leave (1)', 'Karma Dorji', 'Casual leave, until 12 March', 'Present (1)', 'Deki Wangmo', 'School administrator', 'in at 07:52'])
        ->assertSee('Mark Pema Choden');

    // Absent for Tshering, then present for Pema: each moves group, shown as by the office.
    $page->call('mark', $board->tshering->id, 'absent', 'not_marked');
    $page->assertHasNoErrors();
    $page->assertSeeInOrder(['Not marked yet (1)', 'Pema Choden', 'Absent (1)', 'Tshering Wangdi', 'marked by the office']);
    $page->call('mark', $board->leave->principalStaff->id, 'present', 'not_marked');
    $page->assertSeeInOrder(['Not marked yet (0)', 'Present (2)', 'Deki Wangmo', 'Pema Choden', 'marked by the office']);
    expect(inSchool($school, fn (): array => array_map(fn (StaffAttendanceDay $row): string => $row->status->value, StaffAttendanceDay::query()->where('source', 'office')->orderBy('status')->get()->all())))
        ->toBe(['absent', 'present']);

    // An earlier day (?day=), marked there; a day still to come, or nonsense, shows today.
    $past = Livewire::withQueryParams(['day' => '2027-03-08'])->test(Index::class)->assertSee('Not marked yet (4)')
        ->call('mark', $board->tshering->id, 'leave', 'not_marked')->assertSee('On leave (1)');
    expect($past->get('day'))->toBe('2027-03-08')
        ->and(inSchool($school, fn (): array => StaffAttendanceDay::query()->where('date', '2027-03-08')->pluck('staff_id')->all()))->toBe([$board->tshering->id]);
    expect(Livewire::withQueryParams(['day' => '2027-03-11'])->test(Index::class)->get('day'))->toBe('2027-03-10')
        ->and(Livewire::withQueryParams(['day' => 'soon'])->test(Index::class)->get('day'))->toBe('2027-03-10');

    // A weekend shows no buttons; a refusal (here, a status that is none of the three) marks nothing.
    Livewire::withQueryParams(['day' => '2027-03-06'])->test(Index::class)->assertSee('6 Mar is not a working day for anyone')->assertDontSeeHtml('wire:click="mark(');
    $rows = fn (): int => inSchool($school, fn (): int => StaffAttendanceDay::query()->count());
    $before = $rows();
    Livewire::withQueryParams([])->test(Index::class)->assertSet('day', '2027-03-10')->call('mark', $board->tshering->id, 'late', 'not_marked')->assertStatus(404);
    Livewire::test(Index::class)->call('mark', 'not-an-id', 'present', 'not_marked')->assertStatus(404);
    Livewire::test(Index::class)->call('mark', $board->tshering->id, 'present', 'gone')->assertStatus(404);
    expect($rows())->toBe($before);

    // Support may look (staff.attendance.view) but not mark: no buttons, and a mark sent anyway is refused.
    $support = ActsInSchool::asSupport($school);
    $view = Livewire::test(Index::class)->assertOk()->assertSee('Present (2)')->assertSee('Tshering Wangdi')->assertDontSee('Mark Tshering Wangdi');
    $view->call('mark', $board->tshering->id, 'present', 'not_marked')->assertForbidden();
    // Opened by the admin, then sent after the access changed: refused on the request itself.
    ActsInSchool::signedIn($school, $board->leave->admin);
    $opened = Livewire::test(Index::class)->assertOk();
    ActsInSchool::signedIn($school, $support);
    $opened->call('mark', $board->tshering->id, 'present', 'not_marked')->assertForbidden();
    expect($rows())->toBe($before);

    // A facilitator cannot open it.
    ActsInSchool::signedIn($school, $board->leave->karma);
    Livewire::test(Index::class)->assertForbidden();
    ActsInSchool::none();
    http()->actingAs($board->leave->karma);
    http()->get(route('leave.staff_attendance', ['school' => $school]))->assertForbidden();
    http()->actingAs($board->leave->admin);
    http()->get(route('leave.staff_attendance', ['school' => $school, 'day' => '2027-03-08']))->assertOk()->assertSee('Staff attendance')->assertSee('Mon 8 Mar 2027');
});

it('refuses a mark sent for someone the board does not list: archived, or not joined yet on the day (T210)', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;
    inSchool($school, function () use ($board): void {
        Staff::query()->whereKey($board->tshering->id)->update(['archived_at' => now()]);
        Staff::query()->whereKey($board->leave->principalStaff->id)->update(['joined_on' => '2027-03-09']);
    });
    $rows = fn (): int => inSchool($school, fn (): int => StaffAttendanceDay::query()->count());
    $audit = fn (): int => inSchool($school, fn (): int => count(dbRows("select id from audit_events where subject_type = 'leave.staff_day'")));
    [$rowsBefore, $auditBefore] = [$rows(), $audit()];

    ActsInSchool::signedIn($school, $board->leave->admin);
    Livewire::test(Index::class)->assertDontSee('Tshering Wangdi')
        ->call('mark', $board->tshering->id, 'present', 'not_marked')
        ->assertOk()->assertSee('This staff member is archived, so their days cannot be marked.');
    Livewire::withQueryParams(['day' => '2027-03-08'])->test(Index::class)->assertDontSee('Pema Choden')
        ->call('mark', $board->leave->principalStaff->id, 'absent', 'not_marked')
        ->assertOk()->assertSee('This is before they joined the school, so there is no day to mark.');

    expect($rows())->toBe($rowsBefore)
        ->and($audit())->toBe($auditBefore);
});

it('offers only present on a row of approved leave, and refuses absent sent for it anyway (review I1, T216)', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;
    $karma = $board->leave->karmaStaff;
    ActsInSchool::signedIn($school, $board->leave->admin);

    $page = Livewire::test(Index::class)->assertOk();
    $page->assertSeeHtml("mark('{$karma->id}', 'present', 'leave')")
        ->assertDontSeeHtml("mark('{$karma->id}', 'absent'")
        ->assertDontSeeHtml("mark('{$karma->id}', 'leave'")
        // A row on the office's own leave mark (no leave type) keeps all three.
        ->assertSeeHtml("mark('{$board->tshering->id}', 'absent', 'not_marked')");

    $rows = fn (): int => inSchool($school, fn (): int => StaffAttendanceDay::query()->count());
    $before = $rows();
    $page->call('mark', $karma->id, 'absent', 'leave');
    $page->assertOk()
        ->assertSee('Karma Dorji is on approved leave that day. Mark them present if they came in.')
        ->assertDontSee('Marked Karma Dorji absent.');
    expect($rows())->toBe($before);

    // Present goes through: she came in after all.
    $page->call('mark', $karma->id, 'present', 'leave');
    $page->assertHasNoErrors();
    $page->assertSee('Marked Karma Dorji present.')
        ->assertSeeInOrder(['On leave (0)', 'Present (1)', 'Karma Dorji']);
});

it('tells the office of a check-in its board did not show, then marks it on the second press (review Minor 1)', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;
    ActsInSchool::signedIn($school, $board->leave->admin);

    // Drawn at 07:45, before Deki checked in; she checks in at 07:52; the office presses Absent on the old row.
    $page = Livewire::test(Index::class);
    $page->assertSeeInOrder(['Not marked yet (3)', 'Deki Wangmo']);
    $board->dekiChecksInAt0752();
    $deki = $board->leave->adminStaff->id;
    $page->call('mark', $deki, 'absent', 'not_marked');
    $page->assertOk()
        ->assertSee('Deki Wangmo checked in at 07:52. Press again to change it.')
        ->assertSeeInOrder(['Present (1)', 'Deki Wangmo', 'in at 07:52'])
        ->assertSeeHtml("mark('{$deki}', 'absent', 'present')");
    expect(inSchool($school, fn (): string => StaffAttendanceDay::query()->where('staff_id', $deki)->sole()->status->value))->toBe('present');

    // Pressed again, from the redrawn row: marked absent, the kept time worded as when she came in, not as present.
    $page->call('mark', $deki, 'absent', 'present');
    $page->assertHasNoErrors();
    $page->assertSee('Marked Deki Wangmo absent.')
        ->assertSeeInOrder(['Absent (1)', 'Deki Wangmo', 'came in at 07:52', 'marked by the office'])
        ->assertDontSee('School administrator · in at 07:52');
});

it('shows support who is on leave and until when, never the kind of leave (owner decision D38)', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;

    // The office sees the type.
    Livewire::test(Index::class)->assertOk()->assertSee('Casual leave, until 12 March');

    // Support sees that Karma is on leave until Friday, not what kind; nor does the board it reads carry the type.
    ActsInSchool::asSupport($school);
    Livewire::test(Index::class)->assertOk()
        ->assertSee('On leave (1)')->assertSee('Karma Dorji')->assertSee('On leave, until 12 March')
        ->assertDontSee('Casual leave')->assertDontSee('casual');
    $row = fn () => inSchool($school, fn () => app(StaffToday::class)->on(CarbonImmutable::parse('2027-03-10'))->onLeave[0]);
    expect([$row()->name, $row()->leaveTypeName, $row()->leaveUntil?->toDateString()])->toBe(['Karma Dorji', null, '2027-03-12']);

    // Anyone else reads the type: a school role with no staff record here, and a job with nobody signed in.
    app()->instance(AccessContext::class, new AccessContext($board->leave->admin->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));
    expect($row()->leaveTypeName)->toBe('Casual leave');
    app()->forgetInstance(AccessContext::class);
    expect(AccessContext::current())->toBeNull()
        ->and($row()->leaveTypeName)->toBe('Casual leave');
});

it('keeps the leave balances, which tell the kind of leave each person took, from support (D38 fix round)', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;
    ActsInSchool::asSupport($school);

    Livewire::test(LeaveBalances::class)->assertForbidden();
    Livewire::test(LeaveStaffBalances::class, ['staff' => $board->leave->karmaStaff])->assertForbidden();
    expect(AccessContext::current()?->can('leave.balance.view_all'))->toBeFalse()
        ->and(AccessContext::current()?->can('staff.attendance.view'))->toBeTrue();
});

/** A students-only break in the board's school from $first to $last (design 2026-12-18). */
function boardStudentBreak(StaffBoard $board, string $first, string $last): void
{
    inSchool($board->leave->school, fn () => SchoolClosure::factory()->create(['kind' => ClosureKind::Break, 'closed_for' => ClosedFor::Students, 'first_day' => $first, 'last_day' => $last]));
}

it('lists only the staff who work on a students-away day, says how many, and offers their marks', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;
    boardStudentBreak($board, '2027-03-22', '2027-03-26');
    Carbon::setTestNow('2027-03-24 04:00:00');
    ActsInSchool::signedIn($school, $board->leave->admin);
    $away = fn (string $date, int $count): string => __('staff_attendance.board.students_away', ['date' => $date, 'count' => $count]);
    expect($away('24 Mar', 3))->toBe('Students are away on 24 Mar. Staff working that day: 3.');

    // Karma, a facilitator who does not work during breaks, is not on the board; the other three can be marked.
    $page = Livewire::test(Index::class);
    $page->assertSee($away('24 Mar', 3))
        ->assertDontSee(__('staff_attendance.board.not_a_school_day', ['date' => '24 Mar']))
        ->assertSee('Not marked yet (3)')
        ->assertSeeInOrder(['Deki Wangmo', 'Pema Choden', 'Tshering Wangdi'])
        ->assertDontSee('Karma Dorji')
        ->assertSeeHtml("wire:click=\"mark('{$board->tshering->id}', 'present', 'not_marked')\"");
    $page->call('mark', $board->tshering->id, 'present', 'not_marked')->assertHasNoErrors();
    $page->assertSee('Present (1)')->assertSee('Not marked yet (2)');

    // A school day says nothing about students; an earlier day of the break says its own date.
    Livewire::withQueryParams(['day' => '2027-03-19'])->test(Index::class)->assertDontSee('Students are away')->assertSee('Not marked yet (4)');
    Livewire::withQueryParams(['day' => '2027-03-22'])->test(Index::class)->assertSee($away('22 Mar', 3));

    // Someone with a row from before, whose day it is not, still shows, without buttons; a mark sent anyway is refused.
    inSchool($school, fn () => StaffAttendanceDay::factory()->create(['staff_id' => $board->leave->karmaStaff->id, 'date' => '2027-03-24', 'status' => StaffDayStatus::Absent]));
    $withRow = Livewire::withQueryParams(['day' => '2027-03-24'])->test(Index::class);
    $withRow->assertSee($away('24 Mar', 3))
        ->assertSeeInOrder(['Absent (1)', 'Karma Dorji'])
        ->assertDontSeeHtml("mark('{$board->leave->karmaStaff->id}'")
        ->assertSeeHtml("mark('{$board->leave->principalStaff->id}'");
    $withRow->call('mark', $board->leave->karmaStaff->id, 'present', 'absent')->assertSee('This is not a working day, so there is no attendance to mark.');

    // The count leaves out someone who joins later, and someone archived.
    inSchool($school, function () use ($board): void {
        Staff::query()->findOrFail($board->tshering->id)->update(['joined_on' => '2027-03-23']);
        Staff::query()->findOrFail($board->leave->principalStaff->id)->update(['archived_at' => now()]);
    });
    Livewire::withQueryParams(['day' => '2027-03-22'])->test(Index::class)->assertSee($away('22 Mar', 1));
    Livewire::withQueryParams(['day' => '2027-03-23'])->test(Index::class)->assertSee($away('23 Mar', 2));

    // With nobody working during breaks, the day is as any day that is not a school day: the words, and no button.
    // (Switched off on the Monday: a change applies from its day, so one made today would leave the 23rd as it was.)
    Carbon::setTestNow('2027-03-22 04:00:00');
    inSchool($school, fn () => Staff::query()->get()->each(fn (Staff $staff) => app(SaveStaff::class)->handle(['works_during_breaks' => false], $staff)));
    Carbon::setTestNow('2027-03-24 04:00:00');
    Livewire::withQueryParams(['day' => '2027-03-23'])->test(Index::class)
        ->assertSee('23 Mar is not a working day for anyone, so there is nothing to mark.')
        ->assertDontSee('Students are away')
        ->assertDontSee('Not marked yet')
        ->assertDontSeeHtml('wire:click="mark(');
    Livewire::withQueryParams([]);
});

it('counts the staff who work on a students-away day on the home card, and says so in words only when nobody works', function (): void {
    $board = StaffBoard::school();
    $school = $board->leave->school;
    boardStudentBreak($board, '2027-03-22', '2027-03-26');
    Carbon::setTestNow('2027-03-24 04:00:00');
    $url = route('leave.staff_attendance', ['school' => $school]);

    // Students away, three staff at work: counts, no words. Karma is not counted.
    expect(staffTodayNote($board, $board->leave->principal))->toBeNull()
        ->and(staffTodayCard($board, $board->leave->principal))->toBe(['Present' => [0, $url], 'On leave' => [0, $url], 'Absent' => [0, $url], 'Not marked yet' => [3, $url]]);

    // After the last day of the academic year: the same.
    Carbon::setTestNow('2027-12-16 04:00:00');
    expect(staffTodayNote($board, $board->leave->principal))->toBeNull();

    // Nobody works during breaks: the words.
    inSchool($school, fn () => Staff::query()->get()->each(fn (Staff $staff) => app(SaveStaff::class)->handle(['works_during_breaks' => false], $staff)));
    expect(staffTodayNote($board, $board->leave->principal))->toBe(__('staff_attendance.home.not_a_school_day', ['date' => '16 Dec']))
        ->and(staffTodayCard($board, $board->leave->principal))->toBe([]);
});

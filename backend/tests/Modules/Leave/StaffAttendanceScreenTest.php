<?php

declare(strict_types=1);

use App\Modules\Leave\Livewire\StaffAttendance\Index;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Platform\Identity\Models\User;
use App\Platform\Ui\HomeCards;
use App\Platform\Ui\Livewire\SchoolHome;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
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

    // A weekend: nobody is waiting to be marked.
    Carbon::setTestNow('2027-03-13 04:00:00');
    expect(staffTodayCard($board, $board->leave->principal))->toBe([
        'Present' => [0, $url],
        'On leave' => [0, $url],
        'Absent' => [0, $url],
        'Not marked yet' => [0, $url],
    ]);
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
    $page->call('mark', $board->tshering->id, 'absent');
    $page->assertHasNoErrors();
    $page->assertSeeInOrder(['Not marked yet (1)', 'Pema Choden', 'Absent (1)', 'Tshering Wangdi', 'marked by the office']);
    $page->call('mark', $board->leave->principalStaff->id, 'present');
    $page->assertSeeInOrder(['Not marked yet (0)', 'Present (2)', 'Deki Wangmo', 'Pema Choden', 'marked by the office']);
    expect(inSchool($school, fn (): array => array_map(fn (StaffAttendanceDay $row): string => $row->status->value, StaffAttendanceDay::query()->where('source', 'office')->orderBy('status')->get()->all())))
        ->toBe(['absent', 'present']);

    // An earlier day (?day=), marked there; a day still to come, or nonsense, shows today.
    $past = Livewire::withQueryParams(['day' => '2027-03-08'])->test(Index::class)->assertSee('Not marked yet (4)')
        ->call('mark', $board->tshering->id, 'leave')->assertSee('On leave (1)');
    expect($past->get('day'))->toBe('2027-03-08')
        ->and(inSchool($school, fn (): array => StaffAttendanceDay::query()->where('date', '2027-03-08')->pluck('staff_id')->all()))->toBe([$board->tshering->id]);
    expect(Livewire::withQueryParams(['day' => '2027-03-11'])->test(Index::class)->get('day'))->toBe('2027-03-10')
        ->and(Livewire::withQueryParams(['day' => 'soon'])->test(Index::class)->get('day'))->toBe('2027-03-10');

    // A weekend shows no buttons; a refusal (here, a status that is none of the three) marks nothing.
    Livewire::withQueryParams(['day' => '2027-03-06'])->test(Index::class)->assertSee('Not marked yet (0)')->assertDontSeeHtml('wire:click="mark(');
    $rows = fn (): int => inSchool($school, fn (): int => StaffAttendanceDay::query()->count());
    $before = $rows();
    Livewire::withQueryParams([])->test(Index::class)->assertSet('day', '2027-03-10')->call('mark', $board->tshering->id, 'late')->assertStatus(404);
    Livewire::test(Index::class)->call('mark', 'not-an-id', 'present')->assertStatus(404);
    expect($rows())->toBe($before);

    // Support may look (staff.attendance.view) but not mark: no buttons, and a mark sent anyway is refused.
    $support = ActsInSchool::asSupport($school);
    $view = Livewire::test(Index::class)->assertOk()->assertSee('Present (2)')->assertSee('Tshering Wangdi')->assertDontSee('Mark Tshering Wangdi');
    $view->call('mark', $board->tshering->id, 'present')->assertForbidden();
    // Opened by the admin, then sent after the access changed: refused on the request itself.
    ActsInSchool::signedIn($school, $board->leave->admin);
    $opened = Livewire::test(Index::class)->assertOk();
    ActsInSchool::signedIn($school, $support);
    $opened->call('mark', $board->tshering->id, 'present')->assertForbidden();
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
        ->call('mark', $board->tshering->id, 'present')
        ->assertOk()->assertSee('This staff member is archived, so their days cannot be marked.');
    Livewire::withQueryParams(['day' => '2027-03-08'])->test(Index::class)->assertDontSee('Pema Choden')
        ->call('mark', $board->leave->principalStaff->id, 'absent')
        ->assertOk()->assertSee('This is before they joined the school, so there is no day to mark.');

    expect($rows())->toBe($rowsBefore)
        ->and($audit())->toBe($auditBefore);
});

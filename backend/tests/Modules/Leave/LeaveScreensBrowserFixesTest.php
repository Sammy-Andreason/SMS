<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Livewire\Balances\Index as BalancesIndex;
use App\Modules\Leave\Livewire\Balances\Staff as StaffBalances;
use App\Modules\Leave\Livewire\Requests\Show;
use App\Modules\Leave\Livewire\StaffAttendance\Index as StaffBoardScreen;
use App\Modules\Leave\Livewire\Types\Index as TypesIndex;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;
use Tests\Support\StaffBoard;

/*
 * The leave screens' minor findings from the Stage 2 browser test (2026-12-18): M1, M2, M3, M4, M5, M6, M7 and M8.
 * Leave years start in January unless a test says otherwise; the school's day is Thimphu's (UTC+6).
 */

beforeEach(function (): void {
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * LeaveAsks' school with Karma's three days of casual leave in March 2027 approved and a day of casual added by the
 * office, then 2028 opened by the daily run on its first day, so 2027 is closed: casual (10 + 1, no carry) took 3 and
 * lapsed 8; earned (12, carried up to 90) carried 12. The clock is then $now, with Deki (the school admin) signed in.
 *
 * @return array{LeaveAsks, LeaveRequest}
 */
function closedLeaveYear(string $now = '2028-01-10 04:00:00'): array
{
    Carbon::setTestNow('2027-03-10 04:00:00');
    $f = LeaveAsks::school();
    $request = $f->approve($f->principal, $f->ask($f->karma));
    ActsInSchool::signedIn($f->school, $f->admin);
    app(AdjustLeaveBalance::class)->handle($f->karmaStaff, LeaveLedgers::type(LeaveSystemKey::Casual), 1.0, 'From the old register', null);
    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();
    Carbon::setTestNow($now);
    ActsInSchool::signedIn($f->school, $f->admin);

    return [$f, $request];
}

it('says why a future day on the staff board shows today instead (M1)', function (): void {
    $board = StaffBoard::school();
    $said = __('staff_attendance.board.day_shows_today');

    Livewire::test(StaffBoardScreen::class)->assertDontSee($said)
        ->set('day', '2027-03-11')->assertSet('day', '2027-03-10')->assertSee($said)
        // A day that may be shown clears it.
        ->set('day', '2027-03-08')->assertSet('day', '2027-03-08')->assertDontSee($said);
    Livewire::test(StaffBoardScreen::class)->set('day', 'soon')->assertSet('day', '2027-03-10')->assertSee($said);
    Livewire::withQueryParams(['day' => '2027-03-11'])->test(StaffBoardScreen::class)->assertSet('day', '2027-03-10')->assertSee($said);
    Livewire::withQueryParams(['day' => '2027-03-10'])->test(StaffBoardScreen::class)->assertDontSee($said);
});

it('says a future day shows today once, under the Day field and not also as a banner (N1)', function (): void {
    StaffBoard::school();
    $said = __('staff_attendance.board.day_shows_today');

    $html = Livewire::withQueryParams(['day' => '2027-03-11'])->test(StaffBoardScreen::class)->html();
    // Once as the field's own error (not in the snapshot attribute, which holds it too), and no banner.
    expect(substr_count($html, '>'.e($said).'<'))->toBe(1)->and($html)->toContain('class="ui-error"')
        ->and(str_contains($html, 'ui-note-bad'))->toBeFalse();
});

it('marks the mark in force as the pressed button, which the kit styles (M9)', function (): void {
    $board = StaffBoard::school();

    Livewire::test(StaffBoardScreen::class)->assertDontSeeHtml('aria-pressed="true"');
    $board->mark($board->tshering, StaffDayStatus::Absent);
    Livewire::test(StaffBoardScreen::class)->assertSeeInOrder(['Absent (1)', 'Tshering Wangdi'])->assertSeeHtml('aria-pressed="true"');
    expect((string) file_get_contents(resource_path('css/app.css')))->toContain(".ui-btn[aria-pressed='true']");
});

it('names a half-day request once, as half a day (M2)', function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
    $f = LeaveAsks::school();
    $half = $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15', 'half_day' => true]);
    ActsInSchool::signedIn($f->school, $f->principal);

    Livewire::test(Show::class, ['request' => $half])->assertSee(__('leave.days.half'))->assertDontSee('(half day)');
});

it('shows a request of a closed leave year with what became of its days, and says the year closed (M3)', function (): void {
    [$f, $request] = closedLeaveYear();
    ActsInSchool::signedIn($f->school, $f->principal);

    Livewire::test(Show::class, ['request' => $request])
        ->assertSee(__('leave.requests.year_closed', ['year' => '2027']))
        ->assertSeeInOrder(['Granted', '10', 'Carried in', '0', 'Adjusted', '1', 'Taken', '3', 'Carried out', '0', 'Lapsed', '8'])
        ->assertDontSee(__('leave.requests.entitled'))->assertDontSee(__('leave.requests.left'));

    // A request of the year still open shows the balance box as before.
    Carbon::setTestNow('2028-03-01 04:00:00');
    $open = $f->ask($f->karma, ['from_date' => '2028-03-06', 'to_date' => '2028-03-06']);
    ActsInSchool::signedIn($f->school, $f->principal);
    Livewire::test(Show::class, ['request' => $open])
        ->assertSee(__('leave.requests.entitled'))->assertDontSee(__('leave.requests.year_closed', ['year' => '2028']));
});

it('lists a closed year by what each person had, took, carried and lost, not 0 of 0 (M4)', function (): void {
    [$f] = closedLeaveYear();

    $page = Livewire::test(BalancesIndex::class)->set('year', '2027');
    $page->assertSee(__('leave.balances.closed_cell', ['had' => '11', 'taken' => '3', 'carried' => '0', 'lapsed' => '8']))
        ->assertSee(__('leave.balances.closed_cell', ['had' => '12', 'taken' => '0', 'carried' => '12', 'lapsed' => '0']))
        ->assertSee(__('leave.balances.year_closed', ['year' => '2027']))
        ->assertDontSee('0 of 0');

    // The year open now reads as before.
    Livewire::test(BalancesIndex::class)->assertSee('10 of 10')->assertDontSee(__('leave.balances.year_closed', ['year' => '2028']));
    expect($f->karmaStaff->exists)->toBeTrue();
});

it('offers Adjust only for the year it changes, and says so on an older year (M5)', function (): void {
    [$f] = closedLeaveYear('2028-02-01 04:00:00');
    $title = fn (string $year): string => __('leave.adjust.title', ['year' => $year]);

    Livewire::test(StaffBalances::class, ['staff' => $f->karmaStaff])->set('year', '2027')
        ->assertDontSee($title('2028'))->assertDontSeeHtml('wire:submit="saveAdjustment"')
        ->assertSee(__('leave.adjust.other_year', ['year' => '2027', 'current' => '2028']));
    Livewire::test(StaffBalances::class, ['staff' => $f->karmaStaff])
        ->assertSee($title('2028'))->assertSeeHtml('wire:submit="saveAdjustment"')
        ->assertDontSee(__('leave.adjust.other_year', ['year' => '2027', 'current' => '2028']));
});

it('points to the year before only when that year is offered for the person (M6)', function (): void {
    [$f] = closedLeaveYear('2028-01-05 04:00:00');
    $open = __('leave.adjust.late_open', ['year' => '2027', 'date' => '30 Jan 2028']);

    // Karma had 2027: the hint shows. Tashi joined in the new year and never had 2027: it does not.
    Livewire::test(StaffBalances::class, ['staff' => $f->karmaStaff])->assertSee($open);
    $tashi = Staff::factory()->create(['name' => 'Tashi Newcomer', 'joined_on' => '2028-01-05']);
    LeaveLedgers::runDaily();
    Livewire::test(StaffBalances::class, ['staff' => $tashi])->assertDontSee($open)->assertSee(__('leave.adjust.title', ['year' => '2028']));
});

it('names each leave year with its dates in the year lists (M7)', function (): void {
    [$f] = closedLeaveYear();

    Livewire::test(BalancesIndex::class)
        ->assertSee('2027 (1 Jan 2027 to 31 Dec 2027)')->assertSee('2028 (1 Jan 2028 to 31 Dec 2028)');
    Livewire::test(StaffBalances::class, ['staff' => $f->karmaStaff])->assertSee('2027 (1 Jan 2027 to 31 Dec 2027)');
});

it('shows the leave year start as fixed once leave was granted, with no form to change it (M8)', function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);

    Livewire::test(TypesIndex::class)->assertSeeHtml('wire:submit="saveYearStart"')->assertDontSee(__('leave.year_start.opened'));

    LeaveLedgers::grantNow();
    Livewire::test(TypesIndex::class)->assertDontSeeHtml('wire:submit="saveYearStart"')
        ->assertSee(__('leave.year_start.fixed', ['month' => 'January']))->assertSee(__('leave.year_start.opened'));
});

it('stars the reason to turn leave down, not the optional note to approve it (M12)', function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);
    ActsInSchool::signedIn($f->school, $f->principal);
    $star = '<span class="text-bad" aria-hidden="true">*</span>';

    Livewire::test(Show::class, ['request' => $request])->call('askApprove')->assertDontSeeHtml($star)
        ->call('stopAsking')->call('askReject')->assertSeeHtml($star);
});

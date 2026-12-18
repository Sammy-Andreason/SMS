<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\SaveLeaveType;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Livewire\Balances\Staff as StaffBalances;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\People\Models\Staff;
use App\Platform\Http\FieldError;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveLedgers;

/*
 * Days recorded late against the leave year just closed (owner decision D27): for the first 30 days of a new leave
 * year the office may adjust the year before. Its close is counted again as if the days had been there when it closed:
 * days recorded come first out of what lapsed then, and only then out of what was carried into the new year; days
 * given back are carried (up to the cap) or lapse. The closed year still ends at 0 (T19). Leave years start in January;
 * the school's day is Thimphu's (UTC+6).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-15 04:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with Sonam (joined long ago) granted 2027, then 2028 opened by the daily run on its first day, so 2027 is
 * closed: casual (10, no carry) lapses 10, earned (12, carried up to 90) carries 12. Leaves the clock at $now.
 *
 * @return array{Staff, LeaveType, LeaveType}
 */
function closedYear(string $now = '2028-01-10 04:00:00', ?Closure $before = null): array
{
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $staff = Staff::factory()->create(['name' => 'Sonam Wangchuk']);
    LeaveLedgers::grantNow();
    if ($before !== null) {
        $before($staff);
    }
    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();
    Carbon::setTestNow($now);

    return [$staff, LeaveLedgers::type(LeaveSystemKey::Casual), LeaveLedgers::type(LeaveSystemKey::Earned)];
}

/** @return list<array{string, float, int, bool, string|null}> $staff's lines of $type: kind, days, year, tied to an opening, note */
function lateLines(Staff $staff, LeaveType $type): array
{
    return array_values(LeaveLedgerLine::query()->where('staff_id', $staff->id)->where('leave_type_id', $type->id)
        ->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (LeaveLedgerLine $line): array => [$line->kind->value, $line->days, $line->leave_year, $line->opening_id !== null, $line->note])->all());
}

function lateAdjust(Staff $staff, LeaveType $type, float $days, ?int $year, string $note = 'Sick on 30 and 31 December'): void
{
    app(AdjustLeaveBalance::class)->handle($staff, $type, $days, $note, $year);
}

it('takes days recorded late for a type that does not carry out of what lapsed, leaving the new year as it was', function (): void {
    [$staff, $casual] = closedYear();

    lateAdjust($staff, $casual, -2, 2027);

    $old = LeaveLedgers::balance($staff, $casual, 2027);
    expect([$old->granted, $old->adjusted, $old->lapsed, $old->carriedOut, $old->balance])->toBe([10.0, -2.0, 8.0, 0.0, 0.0])
        ->and(LeaveLedgers::balance($staff, $casual, 2028)->balance)->toBe(10.0)
        ->and(array_slice(lateLines($staff, $casual), -2))->toBe([
            ['adjust', -2.0, 2027, false, 'Sick on 30 and 31 December'],
            ['lapse', 2.0, 2027, true, 'Sick on 30 and 31 December'],
        ]);
    // The recount is tied to the opening that closed 2027.
    $opening = LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_type_id', $casual->id)->where('leave_year', 2028)->sole();
    expect(LeaveLedgerLine::query()->where('kind', LedgerKind::Lapse)->where('days', '>', 0)->sole()->opening_id)->toBe($opening->id);
});

it('takes days recorded late for a carrying type out of what was carried, so the two years together drop by them', function (): void {
    [$staff, , $earned] = closedYear();
    expect(LeaveLedgers::balance($staff, $earned, 2028)->balance)->toBe(24.0);

    lateAdjust($staff, $earned, -3, 2027);

    $old = LeaveLedgers::balance($staff, $earned, 2027);
    $new = LeaveLedgers::balance($staff, $earned, 2028);
    expect([$old->carriedForward, $old->carriedOut, $old->adjusted, $old->lapsed, $old->balance])->toBe([0.0, 9.0, -3.0, 0.0, 0.0])
        ->and([$new->granted, $new->carriedForward, $new->balance])->toBe([12.0, 9.0, 21.0])
        ->and(array_slice(lateLines($staff, $earned), -3))->toBe([
            ['adjust', -3.0, 2027, false, 'Sick on 30 and 31 December'],
            ['carry_forward', 3.0, 2027, true, 'Sick on 30 and 31 December'],
            ['carry_forward', -3.0, 2028, true, 'Sick on 30 and 31 December'],
        ]);

    // Days given back are carried again, up to the cap.
    lateAdjust($staff, $earned, 1, 2027, 'Only one day was sick leave');
    expect(LeaveLedgers::balance($staff, $earned, 2027)->balance)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2027)->carriedOut)->toBe(10.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2028)->balance)->toBe(22.0);
});

it('takes late days from the lapsed part first, then the carried part, under a cap', function (): void {
    [$staff] = closedYear(before: function (): void {
        app(SaveLeaveType::class)->handle(null, ['name' => 'Study leave', 'is_paid' => true, 'counting' => 'school_days', 'yearly_days' => '12', 'carries_forward' => true, 'carry_forward_cap' => '5', 'effective_year' => 2027]);
        LeaveLedgers::runDaily();
    });
    $study = LeaveType::query()->where('name', 'Study leave')->sole();
    // 2027 closed with 12 free: 5 carried, 7 lapsed.
    expect([LeaveLedgers::balance($staff, $study, 2027)->carriedOut, LeaveLedgers::balance($staff, $study, 2027)->lapsed])->toBe([5.0, 7.0]);

    // 9 days late: 7 come out of the lapse, 2 out of the carry.
    lateAdjust($staff, $study, -9, 2027);
    $old = LeaveLedgers::balance($staff, $study, 2027);
    expect([$old->carriedOut, $old->lapsed, $old->balance])->toBe([3.0, 0.0, 0.0])
        ->and(LeaveLedgers::balance($staff, $study, 2028)->balance)->toBe(15.0);

    // 4 back: 2 carried up to the cap of 5, 2 lapse.
    lateAdjust($staff, $study, 4, 2027, 'Two of those days were a holiday');
    $old = LeaveLedgers::balance($staff, $study, 2027);
    expect([$old->carriedOut, $old->lapsed, $old->balance])->toBe([5.0, 2.0, 0.0])
        ->and(LeaveLedgers::balance($staff, $study, 2028)->balance)->toBe(17.0);
});

it('refuses more days than were left when the year closed, and carried days the new year has already used', function (): void {
    [$staff, $casual, $earned] = closedYear();

    expect(refusedWith(fn () => lateAdjust($staff, $casual, -10.5, 2027)))->toBe('days|leave.adjust.closed_year_short')
        ->and(__('leave.adjust.closed_year_short', ['days' => '10 days', 'year' => 2027]))->toBe('Only 10 days were left of 2027 when it closed, so no more can be taken from it.');

    // 20 of the 24 earned days of 2028 are used: taking 6 carried days back would leave 2028 below 0.
    lateAdjust($staff, $earned, -20, 2028, 'Paid out');
    expect(refusedWith(fn () => lateAdjust($staff, $earned, -6, 2027)))->toBe('days|leave.adjust.carried_used');
    lateAdjust($staff, $earned, -4, 2027);
    expect(LeaveLedgers::balance($staff, $earned, 2028)->balance)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $earned, 2027)->balance)->toBe(0.0);

    // Nothing else was written by the refusals.
    expect(LeaveLedgerLine::query()->where('kind', LedgerKind::Adjust)->count())->toBe(2);
});

it('allows the year before for the first 30 days of the new leave year only, and no other year', function (): void {
    [$staff, $casual] = closedYear('2028-01-30 04:00:00');

    // 30 January, the 30th day: allowed.
    lateAdjust($staff, $casual, -1, 2027);
    // 31 January (from midnight in Thimphu): refused.
    Carbon::setTestNow('2028-01-30 18:00:00');
    expect(refusedWith(fn () => lateAdjust($staff, $casual, -1, 2027)))->toBe('year|leave.adjust.year_closed')
        ->and(__('leave.adjust.year_closed', ['year' => 2027]))->toBe('2027 cannot be adjusted now. Only the current leave year can, and the year before during the first 30 days of the new one.');

    Carbon::setTestNow('2028-01-10 04:00:00');
    expect(refusedWith(fn () => lateAdjust($staff, $casual, -1, 2026)))->toBe('year|leave.adjust.year_closed')
        ->and(refusedWith(fn () => lateAdjust($staff, $casual, 1, 2029)))->toBe('year|leave.adjust.year_closed');

    // The current year by default, as before.
    lateAdjust($staff, $casual, -1, null);
    expect(LeaveLedgers::balance($staff, $casual, 2028)->balance)->toBe(9.0)
        ->and(LeaveLedgerLine::query()->where('kind', LedgerKind::Adjust)->pluck('leave_year')->all())->toEqualCanonicalizing([2027, 2028]);
});

it('records against the year before as an ordinary line while the new year is not opened yet, and its close counts it', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $staff = Staff::factory()->create();
    LeaveLedgers::grantNow();
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);

    // 1 January 2028, 02:00 in Thimphu: the new leave year has begun, the daily run (00:30 UTC) has not opened it.
    Carbon::setTestNow('2027-12-31 20:00:00');
    lateAdjust($staff, $casual, -2, 2027);
    expect(lateLines($staff, $casual))->toBe([['grant', 10.0, 2027, true, null], ['adjust', -2.0, 2027, false, 'Sick on 30 and 31 December']])
        ->and(refusedWith(fn () => lateAdjust($staff, $casual, -1, null)))->toBe('days|leave.adjust.not_opened');

    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();
    expect(LeaveLedgers::balance($staff, $casual, 2027)->lapsed)->toBe(8.0)
        ->and(LeaveLedgers::balance($staff, $casual, 2027)->balance)->toBe(0.0);
});

it('adjusts the year shown on the screen while it may still be recorded against, else the current year', function (): void {
    [$staff, $casual] = closedYear();

    $page = Livewire::test(StaffBalances::class, ['staff' => $staff])->set('year', '2027')
        ->assertSee(__('leave.adjust.title', ['year' => 2027]))
        ->assertSee(__('leave.adjust.late_hint', ['year' => 2027, 'date' => '30 Jan 2028']))
        ->set('adjustType', $casual->id)->set('adjustDays', '-2')->set('adjustNote', 'Sick on 30 and 31 December')
        ->call('saveAdjustment');
    $page->assertHasNoErrors();
    expect(LeaveLedgers::balance($staff, $casual, 2027)->adjusted)->toBe(-2.0)
        ->and(LeaveLedgers::balance($staff, $casual, 2028)->adjusted)->toBe(0.0);
    $page->assertSee(__('leave.ledger.kind.recount'));

    // The current year's page says the window is open, so the office does not adjust 2028 by mistake (review M8).
    $open = 'Until 30 Jan 2028, days can still be recorded against 2027: choose 2027 above.';
    expect(__('leave.adjust.late_open', ['year' => 2027, 'date' => '30 Jan 2028']))->toBe($open);
    Livewire::test(StaffBalances::class, ['staff' => $staff])->assertSee(__('leave.adjust.title', ['year' => 2028]))
        ->assertSee($open)
        ->assertDontSee(__('leave.adjust.late_hint', ['year' => 2027, 'date' => '30 Jan 2028']));
    $page->assertDontSee($open);

    // After the 30 days, the 2027 page offers no Adjust but names the year it would change (browser test M5), the
    // current year's page adjusts 2028, and says nothing of 2027.
    Carbon::setTestNow('2028-02-01 04:00:00');
    Livewire::test(StaffBalances::class, ['staff' => $staff])->set('year', '2027')
        ->assertDontSee(__('leave.adjust.title', ['year' => 2028]))
        ->assertSee(__('leave.adjust.other_year', ['year' => '2027', 'current' => '2028']));
    Livewire::test(StaffBalances::class, ['staff' => $staff])->assertDontSee('can still be recorded against 2027')
        ->assertSee(__('leave.adjust.title', ['year' => 2028]))
        ->set('adjustType', $casual->id)->set('adjustDays', '1')->set('adjustNote', 'Correction')
        ->call('saveAdjustment')->assertHasNoErrors();
    expect(LeaveLedgers::balance($staff, $casual, 2028)->adjusted)->toBe(1.0);
});

/** The message a late adjustment is refused with, as the office reads it. */
function lateRefusalText(Closure $act): string
{
    try {
        $act();
    } catch (FieldError $e) {
        return (string) __($e->messageKey, $e->replace);
    }

    throw new LogicException('Nothing was refused.');
}

it('names the year and the days left in each refusal of a late record', function (): void {
    [$staff, $casual, $earned] = closedYear();

    expect(lateRefusalText(fn () => lateAdjust($staff, $casual, -1, 2026)))->toBe('2026 cannot be adjusted now. Only the current leave year can, and the year before during the first 30 days of the new one.')
        ->and(lateRefusalText(fn () => lateAdjust($staff, $casual, -11, 2027)))->toBe('Only 10 days were left of 2027 when it closed, so no more can be taken from it.');
    lateAdjust($staff, $earned, -24, 2028, 'Paid out');
    expect(lateRefusalText(fn () => lateAdjust($staff, $earned, -1, 2027)))->toBe('Some of these days were carried into 2028 and are already taken or asked for there. Take away fewer days.');
});

it('takes every day left at the close, to the last half day, and lets a type that carried nothing past a new year below its waiting days', function (): void {
    [$staff, $casual, $earned] = closedYear();

    // 10 lapsed: 9.5, then the last 0.5.
    lateAdjust($staff, $casual, -9.5, 2027);
    lateAdjust($staff, $casual, -0.5, 2027);
    expect(LeaveLedgers::balance($staff, $casual, 2027)->lapsed)->toBe(0.0)
        ->and(LeaveLedgers::balance($staff, $casual, 2027)->balance)->toBe(0.0);

    // Medical carries nothing, so 2028 is not asked, even with more waiting there than its balance.
    $medical = LeaveLedgers::type(LeaveSystemKey::Medical);
    LeaveLedgers::waiting($staff, $medical, '2028-02-01', '2028-02-15', 11, 2028);
    lateAdjust($staff, $medical, -1, 2027);
    expect(LeaveLedgers::balance($staff, $medical, 2027)->adjusted)->toBe(-1.0);

    // One carried day already used in 2028 is refused.
    lateAdjust($staff, $earned, -24, 2028, 'Paid out');
    expect(refusedWith(fn () => lateAdjust($staff, $earned, -1, 2027)))->toBe('days|leave.adjust.carried_used');
});

it('refuses a save from a page drawn for the year before once its window has closed, never moving it to the current year (review I1)', function (): void {
    [$staff, $casual] = closedYear('2028-01-30 04:00:00');

    $page = Livewire::test(StaffBalances::class, ['staff' => $staff])->set('year', '2027')
        ->assertSee(__('leave.adjust.title', ['year' => 2027]))
        ->set('adjustType', $casual->id)->set('adjustDays', '-2')->set('adjustNote', 'Sick on 30 and 31 December');
    // 31 January in Thimphu: the page still says 2027.
    Carbon::setTestNow('2028-01-30 18:00:00');
    $lines = LeaveLedgerLine::query()->count();
    $page->call('saveAdjustment')->assertHasErrors(['year' => __('leave.adjust.year_closed', ['year' => 2027])]);

    expect(LeaveLedgerLine::query()->count())->toBe($lines)
        ->and(LeaveLedgers::balance($staff, $casual, 2028)->adjusted)->toBe(0.0);
});

it('keeps a closed year at its waiting days when days are recorded late, then at 0 once the request is decided (review M2)', function (): void {
    [$staff, $casual] = closedYear(before: function (Staff $staff): void {
        LeaveLedgers::waiting($staff, LeaveSystemKey::Casual, '2027-12-20', '2027-12-21', 2, 2027);
    });
    // 8 free at the close lapsed; the 2 waiting stay held back.
    expect([LeaveLedgers::balance($staff, $casual, 2027)->lapsed, LeaveLedgers::balance($staff, $casual, 2027)->balance])->toBe([8.0, 2.0]);

    lateAdjust($staff, $casual, -3, 2027);
    $old = LeaveLedgers::balance($staff, $casual, 2027);
    expect([$old->adjusted, $old->lapsed, $old->balance, $old->waiting])->toBe([-3.0, 5.0, 2.0, 2.0])
        ->and(refusedWith(fn () => lateAdjust($staff, $casual, -5.5, 2027)))->toBe('days|leave.adjust.closed_year_short');

    LeaveLedgers::reject(LeaveRequest::query()->where('staff_id', $staff->id)->sole());
    expect(LeaveLedgers::balance($staff, $casual, 2027)->balance)->toBe(0.0);
});

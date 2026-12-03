<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CancellationStep;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\Calculation\Input\InForceAllocation;
use App\Modules\Fees\Calculation\LeaverCancellation;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeeBasis;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

// Worked examples (pure: no database) on the template's Nu. 14,000 a month: a half-year of Nu. 84,000 from March
// to August 2026, and single months.

/**
 * A tuition charge of $ngultrum from $from over $months months (counted unless $counted is false: an ad hoc charge's
 * cover), of $basis, with $adjustments and $allocations in force and $concessions behind them.
 *
 * @param  list<InForceAdjustment>  $adjustments
 * @param  list<InForceAllocation>  $allocations
 * @param  list<FeeConcessionFacts>  $concessions
 */
function lsCharge(int $ngultrum = 84_000, int $months = 6, string $from = '2026-03-01', array $adjustments = [], array $allocations = [], array $concessions = [], FeeBasis $basis = FeeBasis::Plan, bool $counted = true, bool $covered = true): ChargeFacts
{
    $start = CarbonImmutable::parse($from);
    $byId = [];
    foreach ($concessions as $concession) {
        $byId[$concession->id] = $concession;
    }

    return new ChargeFacts('tuition', $basis, Money::ngultrum($ngultrum), $counted ? $months : null,
        $covered ? $start : null, $covered ? $start->addMonths($months - 1)->endOfMonth()->startOfDay() : null,
        CarbonImmutable::parse('2026-03-01'), $adjustments, $allocations, $byId, RoundingMode::HalfUpNgultrum);
}

function lsPaid(int $ngultrum, string $id = 'p-1'): InForceAllocation
{
    return new InForceAllocation($id, Money::ngultrum($ngultrum));
}

function lsTaken(AdjustmentKind $kind, int $ngultrum, string $id = 'a-1', ?string $concession = null, ?string $leavingTo = null): InForceAdjustment
{
    return new InForceAdjustment($id, $kind, Money::ngultrum($ngultrum), $concession, $leavingTo === null ? null : CarbonImmutable::parse($leavingTo));
}

function lsPercent(string $rate, string $id = 'c-1'): FeeConcessionFacts
{
    return new FeeConcessionFacts($id, 'tuition', ConcessionMethod::Percent, $rate, null, CarbonImmutable::parse('2026-03-01'), null);
}

function lsFixed(int $ngultrum, string $id = 'c-1'): FeeConcessionFacts
{
    return new FeeConcessionFacts($id, 'tuition', ConcessionMethod::FixedPerMonth, null, Money::ngultrum($ngultrum), CarbonImmutable::parse('2026-03-01'), null);
}

/**
 * The settlement as [charge id, amount or null, first month or null, the mark: first month taken] rows.
 *
 * @param  array<array-key, ChargeFacts>  $charges
 * @return list<array{string, string|null, string|null, string}>
 */
function lsSettle(string $leftOn, array $charges): array
{
    return array_map(fn (LeaverCancellation $c): array => [$c->chargeId, $c->amount?->format(), $c->fromMonth?->toDateString(), $c->leavingFrom->toDateString()],
        LeaverSettlement::for(CarbonImmutable::parse($leftOn), $charges));
}

/**
 * The re-issue as [kind, id, amount] rows.
 *
 * @param  array<array-key, int>  $issued  ngultrum by concession id
 * @return list<array{string, string|null, string}>
 */
function lsReissue(ChargeFacts $charge, array $issued = [], ?string $awayFrom = null, string $back = '2026-07-01'): array
{
    return array_map(fn (CancellationStep $step): array => [$step->kind->value, $step->id, $step->amount->format()],
        LeaverSettlement::reissue($charge, array_map(fn (int $ngultrum): Money => Money::ngultrum($ngultrum), $issued), $awayFrom === null ? null : CarbonImmutable::parse($awayFrom), CarbonImmutable::parse($back)));
}

it('keeps the leaving month and the paid months', function (): void {
    // Left on 20 March with Nu. 35,000 paid: two and a half months. March is the leaving month; April is paid; May is
    // paid in part, so its unpaid Nu. 7,000 goes with June to August, by amount (review I5), marked from May.
    expect(lsSettle('2026-03-20', ['half' => lsCharge(allocations: [lsPaid(35_000)])]))->toBe([['half', 'Nu. 49,000.00', null, '2026-05-01']])
        // Nothing paid: from April. Left in April: from May (the leaving month is charged, D22).
        ->and(lsSettle('2026-03-20', ['half' => lsCharge()]))->toBe([['half', null, '2026-04-01', '2026-04-01']])
        ->and(lsSettle('2026-04-01', ['half' => lsCharge()]))->toBe([['half', null, '2026-05-01', '2026-05-01']])
        // Exactly three months paid: June to August go, by month.
        ->and(lsSettle('2026-03-20', ['half' => lsCharge(allocations: [lsPaid(42_000)])]))->toBe([['half', null, '2026-06-01', '2026-06-01']])
        // All paid: nothing to cancel, nothing refunded.
        ->and(lsSettle('2026-03-20', ['half' => lsCharge(allocations: [lsPaid(84_000)])]))->toBe([]);
});

it('cancels a later month whole, the unpaid part of one paid in part, and leaves a charge within the leaving month alone', function (): void {
    // (A numeric id is still a charge id: PHP keeps such a key as an integer.)
    expect(lsSettle('2026-03-20', [
        '7' => lsCharge(14_000, 1, '2026-06-01'),
        'march' => lsCharge(14_000, 1),
        'april' => lsCharge(14_000, 1, '2026-04-01'),
        'may' => lsCharge(14_000, 1, '2026-05-01', allocations: [lsPaid(1_000)]),
    ]))->toBe([['7', null, '2026-06-01', '2026-06-01'], ['april', null, '2026-04-01', '2026-04-01'], ['may', 'Nu. 13,000.00', null, '2026-05-01']])
        // The half-year ending in the leaving month has nothing after it.
        ->and(lsSettle('2026-08-31', ['half' => lsCharge()]))->toBe([]);
});

it('counts the paid months after the concessions written again on the months kept', function (): void {
    // 25%: Nu. 21,000 in force, Nu. 63,000 to pay. Nu. 42,000 paid: keeping four months (Nu. 56,000 less Nu. 14,000) is
    // the first to cover it, by month: July and August go.
    $concession = [lsTaken(AdjustmentKind::Concession, 21_000, 'a-c', 'c-1')];
    expect(lsSettle('2026-03-20', ['half' => lsCharge(adjustments: $concession, allocations: [lsPaid(42_000)], concessions: [lsPercent('0.25')])]))->toBe([['half', null, '2026-07-01', '2026-07-01']])
        // Nu. 35,000 paid: June is paid in part (Nu. 3,500 of its Nu. 10,500 net). Its unpaid two thirds of its
        // Nu. 14,000 gross go with July and August, the concession written again by share: Nu. 35,000 is left, all paid.
        ->and(lsSettle('2026-03-20', ['half' => lsCharge(adjustments: $concession, allocations: [lsPaid(35_000)], concessions: [lsPercent('0.25')])]))->toBe([['half', 'Nu. 37,333.33', null, '2026-06-01']]);
});

it('settles by amount a charge already cancelled in part, or written off, and a second time adds nothing', function (): void {
    // Nu. 14,000 cancelled by hand: left in May, the gross over the three months kept goes (Nu. 70,000 less 42,000).
    expect(lsSettle('2026-05-10', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 14_000)])]))->toBe([['half', 'Nu. 28,000.00', null, '2026-06-01']])
        // Nu. 50,000 paid: June is paid in part; its unpaid Nu. 6,000 goes with July and August.
        ->and(lsSettle('2026-05-10', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 14_000)], allocations: [lsPaid(50_000)])]))->toBe([['half', 'Nu. 20,000.00', null, '2026-06-01']])
        // Settled from June with April and May paid in part (Nu. 35,000): May's unpaid Nu. 7,000 goes now.
        ->and(lsSettle('2026-03-20', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 42_000)], allocations: [lsPaid(35_000)])]))->toBe([['half', 'Nu. 7,000.00', null, '2026-05-01']])
        // Settled from April, unpaid: nothing more.
        ->and(lsSettle('2026-03-20', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 70_000)])]))->toBe([])
        // A leaving month corrected to earlier: settled from June, now left in March, April and May unpaid: they go.
        ->and(lsSettle('2026-03-20', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 42_000)])]))->toBe([['half', 'Nu. 28,000.00', null, '2026-04-01']])
        // Written off in part (Nu. 80,000): only what is still open is cancelled.
        ->and(lsSettle('2026-03-20', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::WriteOff, 80_000)])]))->toBe([['half', 'Nu. 4,000.00', null, '2026-04-01']])
        // A concession of Nu. 1,000 a month (Nu. 5,000 in force) is written again by share on the months kept: Nu. 3,000
        // of it on Nu. 42,000, so Nu. 38,000 paid is covered (written again whole, it would not be).
        ->and(lsSettle('2026-05-10', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 14_000), lsTaken(AdjustmentKind::Concession, 5_000, 'a-c', 'c-1')], allocations: [lsPaid(38_000)], concessions: [lsFixed(1_000)])]))->toBe([['half', 'Nu. 28,000.00', null, '2026-06-01']])
        // Left, came back (May and June away, cancelled again by the re-issue) and left again in July: August goes;
        // the months away are among the months kept, not against the later ones (re-review N5).
        ->and(lsSettle('2026-07-20', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 28_000, leavingTo: '2026-06-01')])]))->toBe([['half', 'Nu. 14,000.00', null, '2026-08-01']])
        // A re-issue's cancellation from August itself is the later months' own: nothing more.
        ->and(lsSettle('2026-07-20', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 14_000, leavingTo: '2026-08-01')])]))->toBe([])
        // Written off whole: nothing open.
        ->and(lsSettle('2026-03-20', ['half' => lsCharge(adjustments: [lsTaken(AdjustmentKind::WriteOff, 84_000)])]))->toBe([]);
});

it('reads an ad hoc charge\'s cover, never a once charge, nor a charge with no cover', function (): void {
    expect(lsSettle('2026-03-20', [
        'bus' => lsCharge(6_000, 3, '2026-06-01', basis: FeeBasis::AdHoc, counted: false),
        'trip' => lsCharge(9_000, 3, '2026-03-01', basis: FeeBasis::AdHoc, counted: false),
        'development' => lsCharge(10_000, 10, basis: FeeBasis::OncePerYear, counted: false),
        'admission' => lsCharge(5_000, 10, basis: FeeBasis::OnceOnAdmission, counted: false),
        'uniform' => lsCharge(2_000, basis: FeeBasis::AdHoc, counted: false, covered: false),
    ]))->toBe([['bus', 'Nu. 6,000.00', null, '2026-06-01'], ['trip', 'Nu. 6,000.00', null, '2026-04-01']]);
});

it('gives a re-issued charge its concessions back as they were issued, within what is owed', function (): void {
    // A month whose Nu. 1,000 concession was reversed when it was cancelled: written again whole.
    expect(lsReissue(lsCharge(14_000, 1), ['c-1' => 1_000]))->toBe([['concede', 'c-1', 'Nu. 1,000.00']])
        // The half-year kept three months' 25% (Nu. 10,500): reversed, and the Nu. 21,000 issued written again.
        ->and(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Concession, 10_500, 'a-c', 'c-1')]), ['c-1' => 21_000]))->toBe([['reverse_concession', 'a-c', 'Nu. 10,500.00'], ['concede', 'c-1', 'Nu. 21,000.00']])
        // Paid all but Nu. 500: no more than that.
        ->and(lsReissue(lsCharge(14_000, 1, allocations: [lsPaid(13_500)]), ['c-1' => 1_000]))->toBe([['concede', 'c-1', 'Nu. 500.00']])
        // Two concessions share what is owed: Nu. 13,000 paid leaves Nu. 1,000 for both.
        ->and(lsReissue(lsCharge(14_000, 1, allocations: [lsPaid(13_000)]), ['c-1' => 600, 'c-2' => 600]))->toBe([['concede', 'c-1', 'Nu. 600.00'], ['concede', 'c-2', 'Nu. 400.00']])
        // As issued already: nothing. More than issued (or two parts of it): put back to what was issued.
        ->and(lsReissue(lsCharge(14_000, 1, adjustments: [lsTaken(AdjustmentKind::Concession, 1_000, 'a-c', 'c-1')]), ['c-1' => 1_000]))->toBe([])
        ->and(lsReissue(lsCharge(14_000, 1, adjustments: [lsTaken(AdjustmentKind::Concession, 1_200, 'a-c', 'c-1')]), ['c-1' => 1_000]))->toBe([['reverse_concession', 'a-c', 'Nu. 1,200.00'], ['concede', 'c-1', 'Nu. 1,000.00']])
        ->and(lsReissue(lsCharge(14_000, 1, adjustments: [lsTaken(AdjustmentKind::Concession, 500, 'a-1', 'c-1'), lsTaken(AdjustmentKind::Concession, 500, 'a-2', 'c-1')]), ['c-1' => 1_000]))->toBe([])
        // (A numeric concession id is still an id.)
        ->and(lsReissue(lsCharge(14_000, 1), ['7' => 1_000]))->toBe([['concede', '7', 'Nu. 1,000.00']])
        ->and(lsReissue(lsCharge(14_000, 1, adjustments: [lsTaken(AdjustmentKind::Concession, 400, 'a-1', 'c-1'), lsTaken(AdjustmentKind::Concession, 400, 'a-2', 'c-1')]), ['c-1' => 1_000]))->toBe([['reverse_concession', 'a-1', 'Nu. 400.00'], ['reverse_concession', 'a-2', 'Nu. 400.00'], ['concede', 'c-1', 'Nu. 1,000.00']])
        // Owed nothing: nothing.
        ->and(lsReissue(lsCharge(14_000, 1, allocations: [lsPaid(14_000)]), ['c-1' => 1_000]))->toBe([])
        // Still cancelled in part (by hand): the issued concession's share of what is kept.
        ->and(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 14_000)]), ['c-1' => 21_000]))->toBe([['concede', 'c-1', 'Nu. 17,500.00']])
        // No cover, or half a cover (never stored: the database keeps both ends or neither): nothing.
        ->and(lsReissue(lsCharge(2_000, basis: FeeBasis::AdHoc, counted: false, covered: false), ['c-1' => 500]))->toBe([])
        ->and(lsReissue(new ChargeFacts('tuition', FeeBasis::Plan, Money::ngultrum(14_000), 1, CarbonImmutable::parse('2026-03-01'), null, CarbonImmutable::parse('2026-03-01'), [], [], [], RoundingMode::HalfUpNgultrum), ['c-1' => 1_000]))->toBe([]);
});

it('cancels the months away again when the return falls inside the charge', function (): void {
    // Away May and June, back in July: their Nu. 28,000 is cancelled again; the concession is the share of the
    // Nu. 56,000 kept.
    expect(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Concession, 7_000, 'a-c', 'c-1')]), ['c-1' => 21_000], '2026-05-01'))
        ->toBe([['reverse_concession', 'a-c', 'Nu. 7,000.00'], ['cancel', null, 'Nu. 28,000.00'], ['concede', 'c-1', 'Nu. 14,000.00']])
        // Nu. 70,000 paid: only Nu. 14,000 can be cancelled without releasing it; nothing is left for the concession.
        ->and(lsReissue(lsCharge(allocations: [lsPaid(70_000)]), ['c-1' => 21_000], '2026-05-01'))->toBe([['cancel', null, 'Nu. 14,000.00']])
        // The settlement began in the month of return or after: no months away.
        ->and(lsReissue(lsCharge(), [], '2026-07-01'))->toBe([])
        ->and(lsReissue(lsCharge(), [], '2026-08-01'))->toBe([])
        // Back in March, the charge's first month, from away in February: nothing before it to keep, nothing away.
        ->and(lsReissue(lsCharge(14_000, 1, '2026-06-01'), [], '2026-05-01', '2026-06-01'))->toBe([])
        // Away from the charge's first month, back after its last: the whole charge.
        ->and(lsReissue(lsCharge(14_000, 1, '2026-05-01'), [], '2026-05-01', '2026-06-01'))->toBe([['cancel', null, 'Nu. 14,000.00']]);
});

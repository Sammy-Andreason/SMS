<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CancellationStep;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\Calculation\Input\InForceAllocation;
use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use App\Modules\Fees\Calculation\LeaverCancellation;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\LeaverChargedThrough;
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
function lsCharge(int $ngultrum = 84_000, int $months = 6, string $from = '2026-03-01', array $adjustments = [], array $allocations = [], array $concessions = [], FeeBasis $basis = FeeBasis::Plan, bool $counted = true, bool $covered = true, ?int $releasedHeld = null): ChargeFacts
{
    $start = CarbonImmutable::parse($from);
    $byId = [];
    foreach ($concessions as $concession) {
        $byId[$concession->id] = $concession;
    }

    return new ChargeFacts('tuition', $basis, Money::ngultrum($ngultrum), $counted ? $months : null,
        $covered ? $start : null, $covered ? $start->addMonths($months - 1)->endOfMonth()->startOfDay() : null,
        CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-10'), $adjustments, $allocations, $byId, RoundingMode::HalfUpNgultrum,
        $releasedHeld === null ? null : Money::ngultrum($releasedHeld));
}

function lsPaid(int $ngultrum, string $id = 'p-1'): InForceAllocation
{
    return new InForceAllocation($id, Money::ngultrum($ngultrum));
}

function lsTaken(AdjustmentKind $kind, int $ngultrum, string $id = 'a-1', ?string $concession = null, ?string $leavingTo = null, ?string $monthsFrom = null, ?string $leavingFrom = null): InForceAdjustment
{
    $day = fn (?string $month): ?CarbonImmutable => $month === null ? null : CarbonImmutable::parse($month);

    return new InForceAdjustment($id, $kind, Money::ngultrum($ngultrum), $concession, $day($leavingTo), $day($monthsFrom), $day($leavingFrom));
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
 * The re-issue as [kind, id, amount] rows, the settlement's marks having taken $reversed of the charge (ngultrum; by
 * default its whole gross, which no settlement takes more of).
 *
 * @param  array<array-key, int>  $issued  ngultrum by concession id
 * @return list<array{string, string|null, string}>
 */
function lsReissue(ChargeFacts $charge, array $issued = [], ?string $awayFrom = null, string $back = '2026-07-01', ?int $reversed = null): array
{
    return array_map(fn (CancellationStep $step): array => [$step->kind->value, $step->id, $step->amount->format()],
        LeaverSettlement::reissue($charge, array_map(fn (int $ngultrum): Money => Money::ngultrum($ngultrum), $issued), $awayFrom === null ? null : CarbonImmutable::parse($awayFrom), CarbonImmutable::parse($back), $reversed === null ? $charge->amount : Money::ngultrum($reversed)));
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
        ->and(lsReissue(new ChargeFacts('tuition', FeeBasis::Plan, Money::ngultrum(14_000), 1, CarbonImmutable::parse('2026-03-01'), null, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-10'), [], [], [], RoundingMode::HalfUpNgultrum), ['c-1' => 1_000]))->toBe([]);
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

it('cancels the months away again only as far as a cancellation of unknown months left them (L3 fix, seed 18)', function (): void {
    // Nu. 30,000 cancelled by hand, months unknown: it counts against the later months, so from May (the first away)
    // only Nu. 84,000 - 30,000 - 28,000 (March and April) = Nu. 26,000 is left, less than May and June's Nu. 28,000.
    expect(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 30_000)]), [], '2026-05-01'))->toBe([['cancel', null, 'Nu. 26,000.00']])
        // Nu. 35,000 paid as well (May paid in part): what is owed, Nu. 19,000, caps it below the Nu. 26,000 (re-review m3).
        ->and(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 30_000)], allocations: [lsPaid(35_000)]), [], '2026-05-01'))->toBe([['cancel', null, 'Nu. 19,000.00']])
        // Nu. 14,000 by hand leaves them whole (review I3).
        ->and(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 14_000)]), [], '2026-05-01'))->toBe([['cancel', null, 'Nu. 28,000.00']])
        // Nu. 56,000 by hand (D1 review I1): nothing is left from May, so nothing is cancelled again, though May and June
        // were away (the re-issue still records the charge as dealt with: ReissueCancelledMonths).
        ->and(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 56_000)]), [], '2026-05-01'))->toBe([]);
});

it('cancels the months away again no further than the settlement took, when what was paid then is paid no more (money property seed 252)', function (): void {
    // The settlement took Nu. 19,000 (what was owed then: Nu. 35,000 paid); the payment was voided before the return.
    // Nothing paid now, so the months away would price at Nu. 26,000; the re-issue reversed only Nu. 19,000, and
    // cancels no more than that (the principal approved no more).
    expect(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 30_000)]), [], '2026-05-01', reversed: 19_000))->toBe([['cancel', null, 'Nu. 19,000.00']])
        // The concession is written again on the larger part kept: Nu. 84,000 - 30,000 - 19,000 = Nu. 35,000 of it.
        ->and(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 30_000), lsTaken(AdjustmentKind::Concession, 2_000, 'a-c', 'c-1')]), ['c-1' => 8_400], '2026-05-01', reversed: 19_000))
        ->toBe([['reverse_concession', 'a-c', 'Nu. 2,000.00'], ['cancel', null, 'Nu. 19,000.00'], ['concede', 'c-1', 'Nu. 3,500.00']])
        // A settlement that took more than the months away is not reached: they are cancelled at their share.
        ->and(lsReissue(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 30_000)]), [], '2026-05-01', reversed: 26_001))->toBe([['cancel', null, 'Nu. 26,000.00']]);
});

/**
 * A half-year from September 2026 at Nu. 14,000 a month, with $adjustments and $allocations in force.
 *
 * @param  list<InForceAdjustment>  $adjustments
 * @param  list<InForceAllocation>  $allocations
 */
function lsSeptember(array $adjustments, array $allocations = []): ChargeFacts
{
    return lsCharge(from: '2026-09-01', adjustments: $adjustments, allocations: $allocations);
}

it('counts a cancellation that took months only against the months it took (C11 re-review Q2)', function (): void {
    // A half-year from September at Nu. 14,000 a month, Nu. 8,000 taken off November to February by a cheaper price
    // (Nu. 2,000 a month). The student leaves in January: February is cancelled at its price now, Nu. 12,000.
    expect(lsSettle('2027-01-20', ['half' => lsSeptember([lsTaken(AdjustmentKind::Cancellation, 8_000, monthsFrom: '2026-11-01')])]))->toBe([['half', 'Nu. 12,000.00', null, '2027-02-01']])
        // Leaving in December: January and February, Nu. 24,000.
        ->and(lsSettle('2026-12-20', ['half' => lsSeptember([lsTaken(AdjustmentKind::Cancellation, 8_000, monthsFrom: '2026-11-01')])]))->toBe([['half', 'Nu. 24,000.00', null, '2027-01-01']])
        // Leaving in October, before the months it took: November to February, Nu. 48,000.
        ->and(lsSettle('2026-10-20', ['half' => lsSeptember([lsTaken(AdjustmentKind::Cancellation, 8_000, monthsFrom: '2026-11-01')])]))->toBe([['half', 'Nu. 48,000.00', null, '2026-11-01']])
        // A remainder stays with the first months it took: Nu. 8,001 over four months is 2,000.25, 2,000.25, ...
        ->and(lsSettle('2027-01-20', ['half' => lsSeptember([new InForceAdjustment('a-1', AdjustmentKind::Cancellation, Money::chhetrum(800_100), null, null, CarbonImmutable::parse('2026-11-01'))])]))->toBe([['half', 'Nu. 11,999.75', null, '2027-02-01']])
        // A cancellation that took months ending before the leaving (a re-issue's months away, to January): all kept.
        ->and(lsSettle('2027-01-20', ['half' => lsSeptember([lsTaken(AdjustmentKind::Cancellation, 14_000, leavingTo: '2026-12-01', monthsFrom: '2026-12-01')])]))->toBe([['half', 'Nu. 14,000.00', null, '2027-02-01']])
        // A write-off takes no months, whatever it says: February is cancelled whole.
        ->and(lsSettle('2027-01-20', ['half' => lsSeptember([lsTaken(AdjustmentKind::WriteOff, 8_000, monthsFrom: '2026-11-01')])]))->toBe([['half', 'Nu. 14,000.00', null, '2027-02-01']])
        // Months that lie past the charge's own (none of them before the leaving): nothing kept back.
        ->and(lsSettle('2027-01-20', ['half' => lsSeptember([lsTaken(AdjustmentKind::Cancellation, 8_000, monthsFrom: '2027-03-01')])]))->toBe([['half', 'Nu. 6,000.00', null, '2027-02-01']])
        // Paid up to January at the new price: nothing paid is released.
        ->and(lsSettle('2027-01-20', ['half' => lsSeptember([lsTaken(AdjustmentKind::Cancellation, 8_000, monthsFrom: '2026-11-01')], [lsPaid(64_000)])]))->toBe([['half', 'Nu. 12,000.00', null, '2027-02-01']]);
});

/**
 * LeaverSettlement::away() for a student away from $awayFrom to the month before $back, as [amount, leaving from,
 * leaving to], or null.
 *
 * @return array{string, string, string|null}|null
 */
function lsAway(ChargeFacts $charge, string $awayFrom = '2026-05-01', string $back = '2026-07-01'): ?array
{
    $away = LeaverSettlement::away('half', $charge, CarbonImmutable::parse($awayFrom), CarbonImmutable::parse($back));

    return $away === null ? null : [(string) $away->amount?->format(), $away->leavingFrom->toDateString(), $away->leavingTo?->toDateString()];
}

it('cancels a returned student\'s months away when they were never settled (C11 M6)', function (): void {
    // Away May and June from the half-year of March to August: their share of the gross, marked May to June.
    expect(lsAway(lsCharge()))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        ->and(LeaverSettlement::away('half', lsCharge(), CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-07-01'))?->fromMonth)->toBeNull()
        ->and(LeaverSettlement::away('half', lsCharge(), CarbonImmutable::parse('2026-05-01'), CarbonImmutable::parse('2026-07-01'))?->chargeId)->toBe('half')
        // Away from May to past the end of the charge: May to August, marked to August.
        ->and(lsAway(lsCharge(), back: '2026-11-01'))->toBe(['Nu. 56,000.00', '2026-05-01', '2026-08-01'])
        // Within what is owed: what is paid stays on the months still charged (July and August after the return), so
        // Nu. 56,000 paid leaves both months away to cancel, Nu. 70,000 one of them, the whole paid none.
        ->and(lsAway(lsCharge(allocations: [lsPaid(56_000)])))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway(lsCharge(allocations: [lsPaid(70_000)])))->toBe(['Nu. 14,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway(lsCharge(allocations: [lsPaid(84_000)])))->toBeNull()
        // Months already cancelled by month (June to August) or already settled as away are not cancelled again.
        ->and(lsAway(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 42_000, monthsFrom: '2026-06-01')])))->toBe(['Nu. 14,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 28_000, leavingTo: '2026-06-01', leavingFrom: '2026-05-01')])))->toBeNull()
        ->and(lsAway(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 14_000, leavingTo: '2026-05-01', leavingFrom: '2026-05-01')])))->toBe(['Nu. 14,000.00', '2026-05-01', '2026-06-01'])
        // A cancellation by amount has no months: it is not taken to be of the months away; a write-off is no cancellation.
        ->and(lsAway(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 10_000)])))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway(lsCharge(adjustments: [lsTaken(AdjustmentKind::WriteOff, 28_000, monthsFrom: '2026-05-01')])))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        // A remainder: Nu. 100.01 over three months is 33.34, 33.34, 33.33.
        ->and(lsAway(new ChargeFacts('tuition', FeeBasis::Plan, Money::chhetrum(10_001), 3, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-06-30'), CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-04-10'), [], [], [], RoundingMode::HalfUpNgultrum)))->toBe(['Nu. 66.67', '2026-05-01', '2026-06-01'])
        // Months away outside the charge, a charge with no cover, or a once charge: nothing.
        ->and(lsAway(lsCharge(), '2026-09-01', '2026-10-01'))->toBeNull()
        ->and(lsAway(lsCharge(14_000, 1, '2026-04-01')))->toBeNull()
        ->and(lsAway(lsCharge(covered: false)))->toBeNull()
        ->and(lsAway(lsCharge(basis: FeeBasis::OncePerYear, counted: false)))->toBeNull();
});

it('counts money paid and released to advance, still held, as paid: never cancelled into credit (fees F1)', function (): void {
    // Nu. 70,000 paid on the half-year and released to advance, still held: away May and June, only Nu. 14,000 fits,
    // as if it were still on the charge. Nu. 84,000 held: nothing. Nothing held: the whole Nu. 28,000.
    expect(lsAway(lsCharge(releasedHeld: 70_000)))->toBe(['Nu. 14,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway(lsCharge(releasedHeld: 84_000)))->toBeNull()
        ->and(lsAway(lsCharge(allocations: [lsPaid(35_000)], releasedHeld: 35_000)))->toBe(['Nu. 14,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway(lsCharge()))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsCharge()->releasedHeld->isZero())->toBeTrue();
});

it('settles the months away within what is owed once concessions are written again on the part kept (C12 review I1)', function (): void {
    // March to August, Nu. 84,000 with a 50% concession (Nu. 42,000 owed); away May and June (Nu. 28,000 gross).
    $percent = fn (int $paid): ChargeFacts => lsCharge(adjustments: [lsTaken(AdjustmentKind::Concession, 42_000, 'a-c', 'c-1')], allocations: $paid === 0 ? [] : [lsPaid($paid)], concessions: [lsPercent('0.50')]);
    // Paid in full: nothing is owed, so nothing is cancelled (before: Nu. 28,000, which would release money paid).
    expect(lsAway($percent(42_000)))->toBeNull()
        // Nu. 35,000 paid, Nu. 7,000 owed: the gross whose net is what is owed, Nu. 14,000.
        ->and(lsAway($percent(35_000)))->toBe(['Nu. 14,000.00', '2026-05-01', '2026-06-01'])
        // Nu. 21,000 paid: the whole of the months away fits.
        ->and(lsAway($percent(21_000)))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway($percent(0)))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01']);

    // Nu. 1,000 a month off (Nu. 6,000 in force, Nu. 78,000 owed).
    $fixed = fn (int $paid): ChargeFacts => lsCharge(adjustments: [lsTaken(AdjustmentKind::Concession, 6_000, 'a-c', 'c-1')], allocations: $paid === 0 ? [] : [lsPaid($paid)], concessions: [lsFixed(1_000)]);
    expect(lsAway($fixed(78_000)))->toBeNull()
        // Nu. 65,000 paid, Nu. 13,000 owed: May and June net Nu. 26,000, so half of their gross.
        ->and(lsAway($fixed(65_000)))->toBe(['Nu. 14,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway($fixed(52_000)))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        ->and(lsAway($fixed(0)))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01']);

    // Nu. 0.02 owed on Nu. 100.01 at 50%: the share whose net is that rounds to a concession written again that
    // would release money paid, so nothing is cancelled rather than anything paid moving.
    expect(lsAway(new ChargeFacts('tuition', FeeBasis::Plan, Money::chhetrum(10_001), 3, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-06-30'), CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-04-10'),
        [new InForceAdjustment('a-c', AdjustmentKind::Concession, Money::chhetrum(5_000), 'c-1')], [new InForceAllocation('p-1', Money::chhetrum(4_999))], ['c-1' => lsPercent('0.50')], RoundingMode::HalfUpNgultrum)))->toBeNull();
});

it('reads every cancellation after any other adjustment, and one whose months lie past the charge (C16 fix round 1)', function (): void {
    // A write-off before the cheaper price's cancellation still leaves that cancellation counted (as without it).
    expect(lsSettle('2027-01-20', ['half' => lsSeptember([lsTaken(AdjustmentKind::WriteOff, 1_000, 'a-w'), lsTaken(AdjustmentKind::Cancellation, 8_000, monthsFrom: '2026-11-01')])]))->toBe([['half', 'Nu. 12,000.00', null, '2027-02-01']])
        // Months away: a concession before the settlement of the months away is passed over, and they are not
        // cancelled again.
        ->and(lsAway(lsCharge(adjustments: [lsTaken(AdjustmentKind::Concession, 1_000, 'a-c', 'c-1'), lsTaken(AdjustmentKind::Cancellation, 28_000, 'a-2', leavingTo: '2026-06-01', leavingFrom: '2026-05-01')], concessions: [lsFixed(1_000)])))->toBeNull()
        // A cancellation of months past the charge's own takes none of the months away.
        ->and(lsAway(lsCharge(adjustments: [lsTaken(AdjustmentKind::Cancellation, 14_000, monthsFrom: '2026-10-01')])))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01']);
});

it('cancels of the months away the gross whose net is what is owed, on uneven shares (C16 fix round 1)', function (): void {
    // 50% concession, Nu. 38,500 paid of Nu. 42,000: Nu. 3,500 owed, so a quarter of the months away's gross.
    $percent = lsCharge(adjustments: [lsTaken(AdjustmentKind::Concession, 42_000, 'a-c', 'c-1')], allocations: [lsPaid(38_500)], concessions: [lsPercent('0.50')]);
    expect(lsAway($percent))->toBe(['Nu. 7,000.00', '2026-05-01', '2026-06-01']);
});

it('cancels the months away of a full scholarship, though nothing is owed on them (C16 fix round 2, re-review R-I1)', function (): void {
    // A 100% concession, nothing paid: nothing is owed, yet the months away are still charged gross and conceded. They
    // are cancelled (and the concession comes back off the months kept), leaving exactly what is paid, nothing.
    $full = lsCharge(adjustments: [lsTaken(AdjustmentKind::Concession, 84_000, 'a-c', 'c-1')], concessions: [lsPercent('1')]);
    expect(lsAway($full))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01'])
        // Paid in part on a 50% concession, what is left after the whole cancellation is just what is paid: the whole.
        ->and(lsAway(lsCharge(adjustments: [lsTaken(AdjustmentKind::Concession, 42_000, 'a-c', 'c-1')], allocations: [lsPaid(28_000)], concessions: [lsPercent('0.50')])))->toBe(['Nu. 28,000.00', '2026-05-01', '2026-06-01']);
});

/*
 * Charged through (pilot plan F3.1, R35): the day a leaver is charged up to and including. The pilot's two half-years
 * of 2026: March to August 2026 and September 2026 to February 2027.
 */

/** @return list<array{from: CarbonImmutable, to: CarbonImmutable}> */
function lsHalfYears(): array
{
    return [
        ['from' => CarbonImmutable::parse('2026-03-01'), 'to' => CarbonImmutable::parse('2026-08-31')],
        ['from' => CarbonImmutable::parse('2026-09-01'), 'to' => CarbonImmutable::parse('2027-02-28')],
    ];
}

/** @param  list<array{from: CarbonImmutable, to: CarbonImmutable}>|null  $halfYears */
function lsThrough(string $leftOn, LeaverChargedThrough $rule = LeaverChargedThrough::HalfYear, ?array $halfYears = null): string
{
    return LeaverSettlement::chargedThrough(CarbonImmutable::parse($leftOn), $rule, $halfYears ?? lsHalfYears())->toDateString();
}

it('answers the leaving day itself under the month rule', function (): void {
    // Though a half-year holds it: the month rule never reads the periods.
    expect(lsThrough('2026-04-14', LeaverChargedThrough::Month))->toBe('2026-04-14')
        ->and(lsThrough('2026-10-10', LeaverChargedThrough::Month))->toBe('2026-10-10')
        ->and(lsThrough('2026-04-14', LeaverChargedThrough::Month, []))->toBe('2026-04-14');
});

it('answers 31 August 2026 for a leaver of 14 April 2026 and 28 February 2027 for a leaver of 10 October 2026 under the half-year rule', function (): void {
    expect(lsThrough('2026-04-14'))->toBe('2026-08-31')
        ->and(lsThrough('2026-10-10'))->toBe('2027-02-28')
        // The first and last day of each half belong to it.
        ->and(lsThrough('2026-03-01'))->toBe('2026-08-31')
        ->and(lsThrough('2026-08-31'))->toBe('2026-08-31')
        ->and(lsThrough('2026-09-01'))->toBe('2027-02-28')
        ->and(lsThrough('2027-02-28'))->toBe('2027-02-28')
        // The periods in either order.
        ->and(lsThrough('2026-04-14', halfYears: array_reverse(lsHalfYears())))->toBe('2026-08-31');
});

it('compares calendar days and answers one, whatever the zone of the days it is given', function (): void {
    // The school's days as SchoolClock gives them (midnight in Thimphu, the evening before in UTC), and days of a zone
    // behind UTC: the leaving day and the periods are read as the days they show, and the answer is a plain day
    // (midnight UTC).
    foreach (['Asia/Thimphu', 'America/New_York'] as $zone) {
        $zoned = fn (string $day): CarbonImmutable => CarbonImmutable::parse($day, $zone);
        $periods = [['from' => $zoned('2026-03-01'), 'to' => $zoned('2026-08-31')], ['from' => $zoned('2026-09-01'), 'to' => $zoned('2027-02-28')]];
        $through = fn (string $day, LeaverChargedThrough $rule = LeaverChargedThrough::HalfYear): string => LeaverSettlement::chargedThrough($zoned($day), $rule, $periods)->toIso8601String();

        expect($through('2026-03-01'))->toBe('2026-08-31T00:00:00+00:00', $zone)
            ->and($through('2026-08-31'))->toBe('2026-08-31T00:00:00+00:00', $zone)
            ->and($through('2026-09-01'))->toBe('2027-02-28T00:00:00+00:00', $zone)
            ->and($through('2026-02-28'))->toBe('2026-02-28T00:00:00+00:00', $zone)
            ->and($through('2026-04-14', LeaverChargedThrough::Month))->toBe('2026-04-14T00:00:00+00:00', $zone);
    }
});

it('answers the leaving day when no half-year period holds it', function (): void {
    // The day before the first half and the day after the second (R35: charged by the month rule), and a year with no
    // half-yearly rows.
    expect(lsThrough('2026-02-28'))->toBe('2026-02-28')
        ->and(lsThrough('2027-03-01'))->toBe('2027-03-01')
        ->and(lsThrough('2026-04-14', halfYears: []))->toBe('2026-04-14');
});

it('reads the half-years from the year\'s half-yearly calendar rows, from the first of the first month to the last day of the last', function (): void {
    $row = fn (FeePlan $plan, string $from, string $to, string $id): InstalmentFacts => new InstalmentFacts($id, $plan, CarbonImmutable::parse($from), CarbonImmutable::parse($to), CarbonImmutable::parse($from), CarbonImmutable::parse($from)->addDays(9));
    $calendar = [
        $row(FeePlan::Annual, '2026-03-01', '2027-02-28', 'a'),
        $row(FeePlan::HalfYearly, '2026-03-01', '2026-08-31', 'h1'),
        // A row whose cover is kept as any day of its months still spans them whole.
        $row(FeePlan::HalfYearly, '2026-09-15', '2027-02-01', 'h2'),
        $row(FeePlan::Quarterly, '2026-03-01', '2026-05-31', 'q1'),
    ];

    expect(array_map(fn (array $period): array => [$period['from']->toDateString(), $period['to']->toDateString()], LeaverSettlement::halfYears($calendar)))
        ->toBe([['2026-03-01', '2026-08-31'], ['2026-09-01', '2027-02-28']])
        ->and(LeaverSettlement::chargedThrough(CarbonImmutable::parse('2026-09-03'), LeaverChargedThrough::HalfYear, LeaverSettlement::halfYears($calendar))->toDateString())->toBe('2027-02-28')
        ->and(LeaverSettlement::halfYears([$row(FeePlan::Monthly, '2026-03-01', '2026-03-31', 'm')]))->toBe([]);
});

it('settles from the month after the charged-through day: a half-yearly year charge of a leaver of April keeps March to August', function (): void {
    // Nu. 1,68,000 over twelve months from March, nothing paid: charged through 31 August, September to February go,
    // by month. Through the leaving day itself, May to February go.
    $year = lsCharge(168_000, 12);
    $through = LeaverSettlement::chargedThrough(CarbonImmutable::parse('2026-04-14'), LeaverChargedThrough::HalfYear, lsHalfYears());
    expect(array_map(fn (LeaverCancellation $c): array => [$c->amount?->format(), $c->fromMonth?->toDateString(), $c->leavingFrom->toDateString()], LeaverSettlement::for($through, ['y' => $year])))
        ->toBe([[null, '2026-09-01', '2026-09-01']])
        ->and(array_map(fn (LeaverCancellation $c): ?string => $c->fromMonth?->toDateString(), LeaverSettlement::for(CarbonImmutable::parse('2026-04-14'), ['y' => $year])))->toBe(['2026-05-01']);
});

it('keeps a year paid in time less its plan discount whole when its leaver is charged through the half-year (R198)', function (): void {
    // Nu. 1,50,000, Nu. 1,42,500 paid, Nu. 7,500 plan discount in force: the months kept to August are Nu. 75,000, far
    // under what is paid; nothing paid moves, and what is left is the discount itself, so nothing is cancelled and the
    // discount stays. Under either rule.
    $paid = lsCharge(150_000, 12, adjustments: [lsTaken(AdjustmentKind::PlanDiscount, 7_500, 'a-d')], allocations: [lsPaid(142_500)]);
    expect(LeaverSettlement::for(CarbonImmutable::parse('2026-08-31'), ['y' => $paid]))->toBe([])
        ->and(LeaverSettlement::for(CarbonImmutable::parse('2026-04-14'), ['y' => $paid]))->toBe([])
        // Paid Nu. 1,00,000 late, no discount: the months kept run on to October (Nu. 1,00,000), November to February
        // go, Nu. 50,000; the half-year rule never cancels a month that money paid for.
        ->and(array_map(fn (LeaverCancellation $c): ?string => $c->fromMonth?->toDateString(), LeaverSettlement::for(CarbonImmutable::parse('2026-08-31'), ['y' => lsCharge(150_000, 12, allocations: [lsPaid(100_000)])])))->toBe(['2026-11-01']);
});

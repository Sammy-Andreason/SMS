<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CancellationPlan;
use App\Modules\Fees\Calculation\CancellationStep;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\Calculation\Input\InForceAllocation;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeeBasis;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

// Worked examples (pure: no database): design 4.4's charge 100 with a concession of 20, and the template's
// Nu. 14,000 a month on a half-year of Nu. 84,000.

/**
 * A tuition charge of $ngultrum over $months months from March 2026 (none: a charge with no months), issued on
 * $issued, with $adjustments and $allocations in force and $concessions behind them.
 *
 * @param  list<InForceAdjustment>  $adjustments
 * @param  list<InForceAllocation>  $allocations
 * @param  list<FeeConcessionFacts>  $concessions
 */
function cpCharge(int $ngultrum, ?int $months = 1, array $adjustments = [], array $allocations = [], array $concessions = [], string $issued = '2026-03-01'): ChargeFacts
{
    $from = CarbonImmutable::parse('2026-03-01');
    $byId = [];
    foreach ($concessions as $concession) {
        $byId[$concession->id] = $concession;
    }

    return new ChargeFacts('tuition', FeeBasis::Plan, Money::ngultrum($ngultrum), $months,
        $months === null ? null : $from, $months === null ? null : $from->addMonths($months - 1)->endOfMonth()->startOfDay(),
        CarbonImmutable::parse($issued), CarbonImmutable::parse($issued)->addDays(9), $adjustments, $allocations, $byId, RoundingMode::HalfUpNgultrum);
}

function cpPercent(string $rate, string $id = 'c-1', ?string $to = null): FeeConcessionFacts
{
    return new FeeConcessionFacts($id, 'tuition', ConcessionMethod::Percent, $rate, null, CarbonImmutable::parse('2026-03-01'), $to === null ? null : CarbonImmutable::parse($to));
}

function cpFixed(int $ngultrum, string $id = 'c-1', ?string $to = null): FeeConcessionFacts
{
    return new FeeConcessionFacts($id, 'tuition', ConcessionMethod::FixedPerMonth, null, Money::ngultrum($ngultrum), CarbonImmutable::parse('2026-03-01'), $to === null ? null : CarbonImmutable::parse($to));
}

function cpConceded(int $ngultrum, string $id = 'a-c', string $concession = 'c-1'): InForceAdjustment
{
    return new InForceAdjustment($id, AdjustmentKind::Concession, Money::ngultrum($ngultrum), $concession);
}

function cpPaid(int $ngultrum, string $id): InForceAllocation
{
    return new InForceAllocation($id, Money::ngultrum($ngultrum));
}

/**
 * The plan as [kind, id, amount] rows.
 *
 * @return list<array{string, string|null, string}>
 */
function cpSteps(ChargeFacts $charge, ?int $amount = null, ?string $fromMonth = null): array
{
    return array_map(
        fn (CancellationStep $step): array => [$step->kind->value, $step->id, $step->amount->format()],
        CancellationPlan::for($charge, $amount === null ? null : Money::ngultrum($amount), $fromMonth === null ? null : CarbonImmutable::parse($fromMonth)),
    );
}

it('plans release, concession reversal, gross cancellation and re-concession in that order', function (): void {
    // Design 4.4: charge 100, concession 20. The concession is reversed first, then the gross cancelled.
    expect(cpSteps(cpCharge(100, adjustments: [cpConceded(20)], concessions: [cpPercent('0.2')])))->toBe([
        ['reverse_concession', 'a-c', 'Nu. 20.00'],
        ['cancel', null, 'Nu. 100.00'],
    ]);

    // Paid: the 80 paid goes back to advance first.
    expect(cpSteps(cpCharge(100, adjustments: [cpConceded(20)], allocations: [cpPaid(80, 'p-1')], concessions: [cpPercent('0.2')])))->toBe([
        ['release', 'p-1', 'Nu. 80.00'],
        ['reverse_concession', 'a-c', 'Nu. 20.00'],
        ['cancel', null, 'Nu. 100.00'],
    ]);

    // A half-year of Nu. 84,000 with a 25% scholarship (Nu. 21,000), paid Nu. 63,000, its last two months cancelled:
    // Nu. 28,000 of the gross goes, and the four months kept carry 25% of Nu. 56,000 again. Nu. 42,000 is owed on
    // them after the new concession, less than was paid, so the payment goes back to advance whole, and Nu. 42,000
    // of it is put back on them.
    expect(cpSteps(cpCharge(84_000, 6, [cpConceded(21_000)], [cpPaid(63_000, 'p-1')], [cpPercent('0.25')]), fromMonth: '2026-07-01'))->toBe([
        ['release', 'p-1', 'Nu. 63,000.00'],
        ['reverse_concession', 'a-c', 'Nu. 21,000.00'],
        ['cancel', null, 'Nu. 28,000.00'],
        ['concede', 'c-1', 'Nu. 14,000.00'],
        ['put_back', 'p-1', 'Nu. 42,000.00'],
    ]);
});

it('releases allocations in the order given, only while what stays paid is more than the part kept', function (): void {
    // Nu. 14,000 paid as 8,000 then 6,000 (newest first: p-2, p-1); Nu. 5,000 of it cancelled leaves Nu. 9,000: p-2
    // is released, and the Nu. 1,000 p-1 leaves owing is put back from it.
    $charge = cpCharge(14_000, allocations: [cpPaid(6_000, 'p-2'), cpPaid(8_000, 'p-1')]);
    expect(cpSteps($charge, amount: 5_000))->toBe([['release', 'p-2', 'Nu. 6,000.00'], ['cancel', null, 'Nu. 5,000.00'], ['put_back', 'p-2', 'Nu. 1,000.00']])
        // Exactly what is kept stays: nothing released.
        ->and(cpSteps(cpCharge(14_000, allocations: [cpPaid(9_000, 'p-1')]), amount: 5_000))->toBe([['cancel', null, 'Nu. 5,000.00']])
        // A chhetrum over it: released.
        ->and(cpSteps(cpCharge(14_000, allocations: [new InForceAllocation('p-1', Money::chhetrum(900_001))]), amount: 5_000))->toBe([['release', 'p-1', 'Nu. 9,000.01'], ['cancel', null, 'Nu. 5,000.00'], ['put_back', 'p-1', 'Nu. 9,000.00']])
        // The whole charge releases everything.
        ->and(cpSteps($charge))->toBe([['release', 'p-2', 'Nu. 6,000.00'], ['release', 'p-1', 'Nu. 8,000.00'], ['cancel', null, 'Nu. 14,000.00']]);
});

it('cancels what is not already cancelled or written off, and keeps those in force', function (): void {
    $charge = cpCharge(14_000, adjustments: [new InForceAdjustment('w-1', AdjustmentKind::WriteOff, Money::ngultrum(4_000)), cpConceded(1_000)], concessions: [cpFixed(1_000)]);

    expect(CancellationPlan::open($charge)->format())->toBe('Nu. 10,000.00')
        ->and(CancellationPlan::gross($charge, null, null)->format())->toBe('Nu. 10,000.00')
        // The whole: the concession reversed, the Nu. 10,000 not written off cancelled, nothing written again.
        ->and(cpSteps($charge))->toBe([['reverse_concession', 'a-c', 'Nu. 1,000.00'], ['cancel', null, 'Nu. 10,000.00']])
        // Nu. 9,500 of it: the fixed Nu. 1,000 a month would be written again on the Nu. 4,500 kept, but only Nu. 500
        // of it is not written off.
        ->and(cpSteps($charge, amount: 9_500))->toBe([['reverse_concession', 'a-c', 'Nu. 1,000.00'], ['cancel', null, 'Nu. 9,500.00'], ['concede', 'c-1', 'Nu. 500.00']]);

    expect(fn () => CancellationPlan::for($charge, Money::ngultrum(10_001), null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CancellationPlan::for($charge, Money::zero(), null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CancellationPlan::for(cpCharge(14_000, adjustments: [new InForceAdjustment('x', AdjustmentKind::Cancellation, Money::ngultrum(14_000))]), null, null))->toThrow(InvalidArgumentException::class);
    expect(cpSteps($charge, amount: 10_000))->toBe(cpSteps($charge));
});

it('works out the gross of the months dropped, and the whole from the first month', function (): void {
    // Six months of Nu. 84,000: from July drops two (Nu. 28,000); from August one (Nu. 14,000). Nu. 100.01 over three
    // months is split 33.34, 33.34, 33.33: the chhetrum left over stays with the months kept.
    $half = cpCharge(84_000, 6);
    expect(CancellationPlan::gross($half, null, CarbonImmutable::parse('2026-07-01'))->format())->toBe('Nu. 28,000.00')
        ->and(CancellationPlan::gross($half, null, CarbonImmutable::parse('2026-08-01'))->format())->toBe('Nu. 14,000.00')
        ->and(CancellationPlan::gross($half, null, CarbonImmutable::parse('2026-03-01'))->format())->toBe('Nu. 84,000.00')
        ->and(CancellationPlan::gross(new ChargeFacts('t', FeeBasis::Plan, Money::chhetrum(10_001), 3, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-05-31'), CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-10'), [], [], [], RoundingMode::HalfUpNgultrum), null, CarbonImmutable::parse('2026-05-01'))->format())->toBe('Nu. 33.33')
        ->and(CancellationPlan::gross($half, Money::ngultrum(500), null)->format())->toBe('Nu. 500.00')
        ->and(cpSteps($half, fromMonth: '2026-03-01'))->toBe([['cancel', null, 'Nu. 84,000.00']]);

    // A charge with no months has none to drop.
    expect(fn () => CancellationPlan::gross(cpCharge(5_000, null), null, CarbonImmutable::parse('2026-04-01')))->toThrow(InvalidArgumentException::class);
});

it('writes a concession again for the part kept as generation would, never more than it was', function (): void {
    // A fixed Nu. 1,000 a month to May on a half-year: Nu. 3,000. Keeping March to June keeps all three months of it.
    $fixed = cpCharge(84_000, 6, [cpConceded(3_000)], [], [cpFixed(1_000, to: '2026-05-01')]);
    expect(cpSteps($fixed, fromMonth: '2026-07-01'))->toBe([['reverse_concession', 'a-c', 'Nu. 3,000.00'], ['cancel', null, 'Nu. 28,000.00'], ['concede', 'c-1', 'Nu. 3,000.00']])
        // Keeping March and April keeps two of them.
        ->and(cpSteps($fixed, fromMonth: '2026-05-01'))->toBe([['reverse_concession', 'a-c', 'Nu. 3,000.00'], ['cancel', null, 'Nu. 56,000.00'], ['concede', 'c-1', 'Nu. 2,000.00']]);

    // A concession ended later (to May) than it was written (Nu. 1,000 for one month): never more than written.
    expect(cpSteps(cpCharge(84_000, 6, [cpConceded(1_000)], [], [cpFixed(1_000, to: '2026-05-01')]), fromMonth: '2026-07-01'))
        ->toBe([['reverse_concession', 'a-c', 'Nu. 1,000.00'], ['cancel', null, 'Nu. 28,000.00'], ['concede', 'c-1', 'Nu. 1,000.00']]);

    // Two concessions, each written again on what the first left: 50% then 100% of Nu. 14,000 kept of Nu. 28,000.
    $two = cpCharge(28_000, 2, [cpConceded(14_000, 'a-1', 'c-1'), cpConceded(14_000, 'a-2', 'c-2')], [], [cpPercent('0.5', 'c-1'), cpPercent('1', 'c-2')]);
    expect(cpSteps($two, fromMonth: '2026-04-01'))->toBe([
        ['reverse_concession', 'a-1', 'Nu. 14,000.00'], ['reverse_concession', 'a-2', 'Nu. 14,000.00'], ['cancel', null, 'Nu. 14,000.00'],
        ['concede', 'c-1', 'Nu. 7,000.00'], ['concede', 'c-2', 'Nu. 7,000.00'],
    ]);

    // One that would now round to nothing still keeps the part kept's share of what was written (review I3).
    expect(cpSteps(cpCharge(28_000, 2, [cpConceded(100)], [], [cpPercent('0.000001')]), fromMonth: '2026-04-01'))
        ->toBe([['reverse_concession', 'a-c', 'Nu. 100.00'], ['cancel', null, 'Nu. 14,000.00'], ['concede', 'c-1', 'Nu. 50.00']]);
});

it('refuses to cancel by month a charge already part cancelled', function (): void {
    // Review C1: July and August of the half-year are cancelled (Nu. 28,000 in force). "From June" would price the
    // months from the charge's first amount and take more than June: refused until the months taken are stored.
    $once = cpCharge(84_000, 6, [new InForceAdjustment('x-1', AdjustmentKind::Cancellation, Money::ngultrum(28_000))]);
    expect(CancellationPlan::partCancelled($once))->toBeTrue()
        ->and(CancellationPlan::partCancelled(cpCharge(84_000, 6, [new InForceAdjustment('w-1', AdjustmentKind::WriteOff, Money::ngultrum(1_000)), cpConceded(1_000)])))->toBeFalse()
        ->and(fn () => CancellationPlan::gross($once, null, CarbonImmutable::parse('2026-06-01')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CancellationPlan::for($once, null, CarbonImmutable::parse('2026-06-01')))->toThrow(InvalidArgumentException::class)
        // An amount, or all that is left, still may be.
        ->and(CancellationPlan::gross($once, null, null)->format())->toBe('Nu. 56,000.00')
        ->and(CancellationPlan::gross($once, Money::ngultrum(14_000), null)->format())->toBe('Nu. 14,000.00');
});

it('writes the concession again on the gross kept less what was cancelled before', function (): void {
    // Review I1: after July and August (Nu. 28,000) were cancelled and 25% written again on the Nu. 56,000 kept
    // (Nu. 14,000), Nu. 28,000 more is cancelled: 25% of the Nu. 28,000 kept is Nu. 7,000, not 14,000.
    $charge = cpCharge(84_000, 6, [new InForceAdjustment('x-1', AdjustmentKind::Cancellation, Money::ngultrum(28_000)), cpConceded(14_000)], [], [cpPercent('0.25')]);
    expect(cpSteps($charge, amount: 28_000))->toBe([['reverse_concession', 'a-c', 'Nu. 14,000.00'], ['cancel', null, 'Nu. 28,000.00'], ['concede', 'c-1', 'Nu. 7,000.00']]);

    // A write-off stays in the gross kept (the fee was earned): 25% of Nu. 84,000 less the Nu. 28,000 cancelled now.
    $writtenOff = cpCharge(84_000, 6, [new InForceAdjustment('w-1', AdjustmentKind::WriteOff, Money::ngultrum(10_000)), cpConceded(21_000)], [], [cpPercent('0.25')]);
    expect(cpSteps($writtenOff, fromMonth: '2026-07-01'))->toBe([['reverse_concession', 'a-c', 'Nu. 21,000.00'], ['cancel', null, 'Nu. 28,000.00'], ['concede', 'c-1', 'Nu. 14,000.00']]);
});

it('never writes less than the part kept\'s share of what was written', function (): void {
    // Review I3, scenario A: 25% written on September's half-year (Nu. 21,000), the concession since ended in August,
    // so not in force for September. January and February cancelled: the four months kept keep their share, by gross.
    $september = new ChargeFacts('tuition', FeeBasis::Plan, Money::ngultrum(84_000), 6, CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2027-02-28'),
        CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-10'), [cpConceded(21_000)], [], ['c-1' => cpPercent('0.25', to: '2026-08-01')], RoundingMode::HalfUpNgultrum);
    expect(cpSteps($september, fromMonth: '2027-01-01'))->toBe([['reverse_concession', 'a-c', 'Nu. 21,000.00'], ['cancel', null, 'Nu. 28,000.00'], ['concede', 'c-1', 'Nu. 14,000.00']]);

    // Scenario B: a fixed Nu. 1,000 a month written as Nu. 6,000, since ended to May. Cancelling July and August keeps
    // four of the six months written: Nu. 4,000 (as it stands now it would be only March to May, Nu. 3,000).
    expect(cpSteps(cpCharge(84_000, 6, [cpConceded(6_000)], [], [cpFixed(1_000, to: '2026-05-01')]), fromMonth: '2026-07-01'))
        ->toBe([['reverse_concession', 'a-c', 'Nu. 6,000.00'], ['cancel', null, 'Nu. 28,000.00'], ['concede', 'c-1', 'Nu. 4,000.00']]);

    // An amount cancelled from a fixed concession's charge drops no months: all of it is kept, within the room.
    expect(cpSteps(cpCharge(84_000, 6, [cpConceded(6_000)], [], [cpFixed(1_000, to: '2026-05-01')]), amount: 10_000))
        ->toBe([['reverse_concession', 'a-c', 'Nu. 6,000.00'], ['cancel', null, 'Nu. 10,000.00'], ['concede', 'c-1', 'Nu. 6,000.00']]);
});

it('puts released money back on the charge, up to what it still owes', function (): void {
    // Review I2: the half-year paid Nu. 63,000 in one payment, July and August cancelled. The payment is released
    // whole (more stays paid than the Nu. 42,000 the months kept owe), and Nu. 42,000 of it is put back: they owe
    // nothing, and Nu. 21,000 is advance.
    $paid = cpCharge(84_000, 6, [cpConceded(21_000)], [cpPaid(63_000, 'p-1')], [cpPercent('0.25')]);
    expect(cpSteps($paid, fromMonth: '2026-07-01'))->toBe([
        ['release', 'p-1', 'Nu. 63,000.00'],
        ['reverse_concession', 'a-c', 'Nu. 21,000.00'],
        ['cancel', null, 'Nu. 28,000.00'],
        ['concede', 'c-1', 'Nu. 14,000.00'],
        ['put_back', 'p-1', 'Nu. 42,000.00'],
    ]);

    // Two payments, newest released first: what the one kept leaves owing is put back from the one released.
    expect(cpSteps(cpCharge(14_000, allocations: [cpPaid(6_000, 'p-2'), cpPaid(8_000, 'p-1')]), amount: 5_000))
        ->toBe([['release', 'p-2', 'Nu. 6,000.00'], ['cancel', null, 'Nu. 5,000.00'], ['put_back', 'p-2', 'Nu. 1,000.00']])
        // Released in the order given, put back in that order until nothing is owed.
        ->and(cpSteps(cpCharge(14_000, allocations: [cpPaid(6_000, 'p-2'), cpPaid(8_000, 'p-1')]), amount: 12_000))
        ->toBe([['release', 'p-2', 'Nu. 6,000.00'], ['release', 'p-1', 'Nu. 8,000.00'], ['cancel', null, 'Nu. 12,000.00'], ['put_back', 'p-2', 'Nu. 2,000.00']])
        // The whole charge puts nothing back.
        ->and(array_column(cpSteps(cpCharge(14_000, allocations: [cpPaid(14_000, 'p-1')])), 0))->toBe(['release', 'cancel']);
});

it('works a request out again, refusing one whose gross is no longer what was asked', function (): void {
    $half = cpCharge(84_000, 6, [cpConceded(21_000)], [], [cpPercent('0.25')]);
    expect(array_map(fn (CancellationStep $step): string => $step->kind->value.' '.$step->amount->format(), CancellationPlan::forRequest($half, Money::ngultrum(28_000), CarbonImmutable::parse('2026-07-01'))))
        ->toBe(['reverse_concession Nu. 21,000.00', 'cancel Nu. 28,000.00', 'concede Nu. 14,000.00'])
        ->and(array_column(array_map(fn (CancellationStep $step): array => [$step->kind->value], CancellationPlan::forRequest($half, Money::ngultrum(5_000), null)), 0))->toBe(['reverse_concession', 'cancel', 'concede'])
        // The months now price otherwise than the amount asked: refused.
        ->and(fn () => CancellationPlan::forRequest($half, Money::ngultrum(27_000), CarbonImmutable::parse('2026-07-01')))->toThrow(InvalidArgumentException::class)
        // More than is open now: refused.
        ->and(fn () => CancellationPlan::forRequest($half, Money::ngultrum(84_001), null))->toThrow(InvalidArgumentException::class);
});

it('asks for approval when the charge is paid in part or more, or older than its issue month', function (): void {
    $today = CarbonImmutable::parse('2026-03-31');
    expect(CancellationPlan::needsApproval(cpCharge(14_000), $today))->toBeFalse()
        ->and(CancellationPlan::needsApproval(cpCharge(14_000, issued: '2026-03-31'), CarbonImmutable::parse('2026-03-01')))->toBeFalse()
        ->and(CancellationPlan::needsApproval(cpCharge(14_000, adjustments: [cpConceded(1_000)]), $today))->toBeFalse()
        ->and(CancellationPlan::needsApproval(cpCharge(14_000, allocations: [new InForceAllocation('p', Money::chhetrum(1))]), $today))->toBeTrue()
        ->and(CancellationPlan::needsApproval(cpCharge(14_000), CarbonImmutable::parse('2026-04-01')))->toBeTrue()
        ->and(CancellationPlan::needsApproval(cpCharge(14_000, issued: '2026-02-28'), CarbonImmutable::parse('2026-03-01')))->toBeTrue();
});

it('writes again what one concession was written in all, of a concession not known, and of a numeric id (C16 fix round 1)', function (): void {
    // One concession written twice on the charge (Nu. 3,000 and Nu. 4,000): both count as what it was written, the
    // most it is written again (50% of the Nu. 14,000 kept would be Nu. 7,000; Nu. 4,000 alone would cap it).
    $twice = cpCharge(28_000, 2, [cpConceded(3_000, 'a-1'), cpConceded(4_000, 'a-2')], [], [cpPercent('0.5')]);
    expect(cpSteps($twice, fromMonth: '2026-04-01'))->toBe([
        ['reverse_concession', 'a-1', 'Nu. 3,000.00'], ['reverse_concession', 'a-2', 'Nu. 4,000.00'], ['cancel', null, 'Nu. 14,000.00'],
        ['concede', 'c-1', 'Nu. 7,000.00'],
    ])
        // Written under a concession the charge's facts no longer hold: by its share of the gross.
        ->and(cpSteps(cpCharge(28_000, 2, [cpConceded(7_000)]), fromMonth: '2026-04-01'))->toBe([
            ['reverse_concession', 'a-c', 'Nu. 7,000.00'], ['cancel', null, 'Nu. 14,000.00'], ['concede', 'c-1', 'Nu. 3,500.00'],
        ])
        // A concession whose id reads as a number keeps it as text.
        ->and(cpSteps(cpCharge(28_000, 2, [cpConceded(7_000, 'a-c', '7')], [], [cpPercent('0.25', '7')]), fromMonth: '2026-04-01'))->toBe([
            ['reverse_concession', 'a-c', 'Nu. 7,000.00'], ['cancel', null, 'Nu. 14,000.00'], ['concede', '7', 'Nu. 3,500.00'],
        ]);
});

/**
 * A tuition charge of $ngultrum built as given, its months and cover not tied to each other as cpCharge ties them.
 *
 * @param  list<InForceAdjustment>  $adjustments
 * @param  list<FeeConcessionFacts>  $concessions
 */
function cpFacts(int $ngultrum, ?int $months, ?string $from, ?string $to, array $adjustments = [], array $concessions = []): ChargeFacts
{
    $byId = [];
    foreach ($concessions as $concession) {
        $byId[$concession->id] = $concession;
    }

    return new ChargeFacts('tuition', FeeBasis::Plan, Money::ngultrum($ngultrum), $months, $from === null ? null : CarbonImmutable::parse($from), $to === null ? null : CarbonImmutable::parse($to),
        CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-10'), $adjustments, [], $byId, RoundingMode::HalfUpNgultrum);
}

it('refuses by month a charge that covers months but counts none, and one with half a cover', function (): void {
    $april = CarbonImmutable::parse('2026-04-01');

    // A once-a-year charge covers its year but counts no months: none to drop.
    expect(fn () => CancellationPlan::gross(cpFacts(5_000, null, '2026-03-01', '2027-02-28'), null, $april))->toThrow(InvalidArgumentException::class, 'A charge with no months has none to cancel from a month.')
        // Half a cover (the database refuses one; the plan does too): no months to price either.
        ->and(fn () => CancellationPlan::gross(cpFacts(5_000, 6, null, '2026-08-31'), null, $april))->toThrow(InvalidArgumentException::class, 'A charge with no months has none to cancel from a month.')
        ->and(fn () => CancellationPlan::gross(cpFacts(5_000, 6, '2026-03-01', null), null, $april))->toThrow(InvalidArgumentException::class, 'A charge with no months has none to cancel from a month.');
});

it('takes all that is open, not the whole amount, when every month is dropped', function (): void {
    // Nu. 4,000 written off: from the first month, or before it, what is open goes, and the write-off stays.
    $writtenOff = cpCharge(84_000, 6, [new InForceAdjustment('w-1', AdjustmentKind::WriteOff, Money::ngultrum(4_000))]);

    expect(CancellationPlan::gross($writtenOff, null, CarbonImmutable::parse('2026-03-01'))->format())->toBe('Nu. 80,000.00')
        ->and(CancellationPlan::gross($writtenOff, null, CarbonImmutable::parse('2026-02-01'))->format())->toBe('Nu. 80,000.00')
        ->and(cpSteps($writtenOff, fromMonth: '2026-03-01'))->toBe([['cancel', null, 'Nu. 80,000.00']]);
});

it('works no concession out again on a charge cancelled whole, whatever months it counts', function (): void {
    // March and April covered but one month counted (a module's charge may): nothing is kept, so nothing is priced
    // by month, and the fixed concession is only reversed.
    $charge = cpFacts(2_000, 1, '2026-03-01', '2026-04-30', [cpConceded(1_000)], [cpFixed(1_000)]);

    expect(cpSteps($charge))->toBe([['reverse_concession', 'a-c', 'Nu. 1,000.00'], ['cancel', null, 'Nu. 2,000.00']]);
});

it('writes a concession again by its share of the gross on a charge with half a cover', function (): void {
    // A cover with a start and no end prices no months: 25% written as Nu. 2,500, half the gross kept, half of it again.
    $charge = cpFacts(10_000, null, '2026-03-01', null, [cpConceded(2_500)], [cpPercent('0.25')]);

    expect(cpSteps($charge, amount: 5_000))->toBe([['reverse_concession', 'a-c', 'Nu. 2,500.00'], ['cancel', null, 'Nu. 5,000.00'], ['concede', 'c-1', 'Nu. 1,250.00']]);
});

it('plans the reversal of a plan discount in force with the concessions, and writes only the concessions again', function (): void {
    // Nu. 12,000 a month for a year, a 10% concession (Nu. 14,400), the plan discount given (Nu. 6,480: 5% of the
    // Nu. 1,29,600 left) and the net Nu. 1,23,120 paid. Cancelled from September (six months of twelve, Nu. 72,000):
    // the payment released, the concession and the discount reversed, the gross cancelled, the concession written
    // again on the six months kept (Nu. 7,200), and no discount: the cancellation ended the offer (R31). Of the money
    // released, what the part kept owes is put back, Nu. 64,800.
    $charge = cpCharge(144_000, 12, [cpConceded(14_400), new InForceAdjustment('a-d', AdjustmentKind::PlanDiscount, Money::ngultrum(6_480), null)], [cpPaid(123_120, 'p-1')], [cpPercent('0.1')]);

    expect(cpSteps($charge, fromMonth: '2026-09-01'))->toBe([
        ['release', 'p-1', 'Nu. 123,120.00'],
        ['reverse_concession', 'a-c', 'Nu. 14,400.00'],
        ['reverse_discount', 'a-d', 'Nu. 6,480.00'],
        ['cancel', null, 'Nu. 72,000.00'],
        ['concede', 'c-1', 'Nu. 7,200.00'],
        ['put_back', 'p-1', 'Nu. 64,800.00'],
    ]);
});

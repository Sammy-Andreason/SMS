<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\ChargeStatus;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\Calculation\Input\InForceAllocation;
use App\Modules\Fees\ChargeState;
use App\Modules\Fees\FeeBasis;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use Carbon\CarbonImmutable;

// Worked examples (pure: no database): March's tuition of Nu. 14,000, issued 1 March 2026 and due on the 10th (D4),
// with what is in force on it, named as the screens name it (design 3.6, "Status words").

/**
 * @param  list<array{AdjustmentKind, int}>  $taken  adjustments in force, [kind, ngultrum]
 * @param  list<int>  $paid  allocations in force, ngultrum
 */
function csCharge(array $taken = [], array $paid = [], int $ngultrum = 14_000): ChargeFacts
{
    $adjustments = [];
    foreach ($taken as $i => [$kind, $amount]) {
        $adjustments[] = new InForceAdjustment("a-{$i}", $kind, Money::ngultrum($amount));
    }
    $allocations = [];
    foreach ($paid as $i => $amount) {
        $allocations[] = new InForceAllocation("p-{$i}", Money::ngultrum($amount));
    }

    return new ChargeFacts('tuition', FeeBasis::Plan, Money::ngultrum($ngultrum), 1, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-31'),
        CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-03-10'), $adjustments, $allocations, [], RoundingMode::HalfUpNgultrum);
}

function csOn(ChargeFacts $charge, string $today, int $grace = 0): string
{
    return ChargeStatus::of($charge, CarbonImmutable::parse($today), $grace)->value;
}

it('names each status from the dates and amounts', function (): void {
    $open = csCharge();

    // Owed and not yet due: the due day is still ahead (an instant late on the day before counts as that day).
    expect(csOn($open, '2026-03-09'))->toBe('not_yet_due')
        ->and(ChargeStatus::of($open, CarbonImmutable::parse('2026-03-09 23:59:59', 'Asia/Thimphu'), 0))->toBe(ChargeState::NotYetDue)
        // Due from the due day to the due day plus the grace days (D4: none by default).
        ->and(csOn($open, '2026-03-10'))->toBe('due')
        ->and(csOn($open, '2026-03-11'))->toBe('overdue')
        ->and(csOn($open, '2026-03-11', grace: 1))->toBe('due')
        ->and(csOn($open, '2026-03-13', grace: 3))->toBe('due')
        ->and(csOn($open, '2026-03-14', grace: 3))->toBe('overdue')
        ->and(csOn($open, '2026-03-09', grace: 3))->toBe('not_yet_due');

    // Paid in part: so named until it is overdue, which wins (the office chases what is late, paid in part or not).
    $part = csCharge(paid: [6_000]);
    expect(csOn($part, '2026-03-05'))->toBe('part_paid')
        ->and(csOn($part, '2026-03-10'))->toBe('part_paid')
        ->and(csOn($part, '2026-03-11'))->toBe('overdue')
        ->and(csOn($part, '2026-03-12', grace: 2))->toBe('part_paid');

    // A concession or a part written off or cancelled is not paid: what is left is due, then overdue.
    expect(csOn(csCharge([[AdjustmentKind::Concession, 2_000]]), '2026-03-10'))->toBe('due')
        ->and(csOn(csCharge([[AdjustmentKind::WriteOff, 4_000]]), '2026-03-11'))->toBe('overdue')
        ->and(csOn(csCharge([[AdjustmentKind::Cancellation, 7_000]]), '2026-03-05'))->toBe('not_yet_due');

    // Nothing owed: paid (whenever, and however much a concession took), cancelled, or written off.
    expect(csOn(csCharge(paid: [14_000]), '2026-03-05'))->toBe('paid')
        ->and(csOn(csCharge(paid: [10_000, 4_000]), '2026-04-30'))->toBe('paid')
        ->and(csOn(csCharge([[AdjustmentKind::Concession, 2_000]], [12_000]), '2026-04-30'))->toBe('paid')
        // A scholarship of the whole: nothing is owed and nothing is late.
        ->and(csOn(csCharge([[AdjustmentKind::Concession, 14_000]]), '2026-04-30'))->toBe('paid')
        ->and(csOn(csCharge([[AdjustmentKind::Cancellation, 14_000]]), '2026-04-30'))->toBe('cancelled')
        // The months kept of a part cancellation paid: paid.
        ->and(csOn(csCharge([[AdjustmentKind::Cancellation, 8_000]], [6_000]), '2026-04-30'))->toBe('paid')
        ->and(csOn(csCharge([[AdjustmentKind::WriteOff, 14_000]]), '2026-04-30'))->toBe('written_off')
        // What was not paid written off: written off, over paid and cancelled.
        ->and(csOn(csCharge([[AdjustmentKind::WriteOff, 8_000]], [6_000]), '2026-04-30'))->toBe('written_off')
        ->and(csOn(csCharge([[AdjustmentKind::Cancellation, 6_000], [AdjustmentKind::WriteOff, 8_000]]), '2026-04-30'))->toBe('written_off');

    // The word is a translated label on the screens.
    expect(ChargeState::Overdue->label())->toBe(__('fees.status.word.overdue'))
        ->and(ChargeState::Overdue->owing())->toBeTrue()
        ->and(ChargeState::PartPaid->owing())->toBeTrue()
        ->and(ChargeState::Due->owing())->toBeTrue()
        ->and(ChargeState::NotYetDue->owing())->toBeTrue()
        ->and(ChargeState::Paid->owing())->toBeFalse()
        ->and(ChargeState::Cancelled->owing())->toBeFalse()
        ->and(ChargeState::WrittenOff->owing())->toBeFalse();
});

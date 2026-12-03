<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\ChargeState;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A charge's status word (design 3.6; C12), pure. With something still owed (its amount less its adjustments and its
 * allocations in force): overdue once today is past the due day plus $graceDays (D4, `fees.grace_days`), else part
 * paid when an allocation is in force, else due from the due day on, else not yet due. Overdue wins over part paid:
 * what is late is chased, paid in part or not. With nothing owed: written off when a write-off is in force, else paid
 * when an allocation is (a part cancelled and the rest paid is paid), else cancelled when a cancellation is, else paid
 * (a concession of the whole: nothing is owed, nothing is late). Days are calendar days (CalendarDay).
 *
 * Queries\FeeStatus's overdue sum reads the same rule in SQL (`due_on + grace < today`, owed above nothing).
 */
final class ChargeStatus
{
    public static function of(ChargeFacts $charge, CarbonImmutable $today, int $graceDays): ChargeState
    {
        $taken = [];
        foreach (AdjustmentKind::cases() as $kind) {
            $taken[$kind->value] = Money::zero();
        }
        foreach ($charge->adjustments as $adjustment) {
            $taken[$adjustment->kind->value] = $taken[$adjustment->kind->value]->plus($adjustment->amount);
        }
        $paid = $charge->paid();
        // Money::sum adds every value, whatever its keys: a list for the type only (C16 fix round 1).
        $owed = $charge->amount->minusAllowingNegative(Money::sum(array_values($taken)))->minusAllowingNegative($paid); // @pest-mutate-ignore: UnwrapArrayValues
        $day = CalendarDay::of($today);

        if ($owed->isPositive()) {
            return match (true) {
                $day->greaterThan($charge->dueOn->addDays($graceDays)) => ChargeState::Overdue,
                $paid->isPositive() => ChargeState::PartPaid,
                $day->lessThan($charge->dueOn) => ChargeState::NotYetDue,
                default => ChargeState::Due,
            };
        }

        return match (true) {
            $taken[AdjustmentKind::WriteOff->value]->isPositive() => ChargeState::WrittenOff,
            $paid->isPositive() => ChargeState::Paid,
            $taken[AdjustmentKind::Cancellation->value]->isPositive() => ChargeState::Cancelled,
            default => ChargeState::Paid,
        };
    }
}

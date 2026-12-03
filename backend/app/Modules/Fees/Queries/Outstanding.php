<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * What is still owed on charges (design 3.6), always computed, never stored: a charge's amount less its adjustments
 * in force (C6, C10a: those that reverse none and that none reverses; the over-settlement trigger sums the same) and
 * its allocations in force (C7a adds them here).
 */
final class Outstanding
{
    /**
     * What is owed on each of $charges (already loaded), by charge id: one read of their adjustments in force.
     *
     * @param  iterable<FeeCharge>  $charges
     * @return array<string, Money>
     */
    public static function of(iterable $charges): array
    {
        $owed = [];
        foreach ($charges as $charge) {
            $owed[$charge->id] = $charge->amount;
        }
        if ($owed === []) {
            return [];
        }

        foreach (self::inForce()->whereIn('fee_charge_id', array_keys($owed))->get(['fee_charge_id', 'amount']) as $adjustment) {
            $owed[$adjustment->fee_charge_id] = $owed[$adjustment->fee_charge_id]->minus($adjustment->amount);
        }

        return $owed;
    }

    /**
     * What each student owes over all their charges, by student id; those owing nothing left out.
     *
     * @return array<string, Money>
     */
    public static function perStudent(): array
    {
        $adjusted = self::inForce()->join('fee_charges as c', 'c.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->selectRaw('c.student_id, sum(fee_charge_adjustments.amount)::bigint as adjusted')->groupBy('c.student_id')->toBase()->get();
        $off = [];
        foreach ($adjusted as $row) {
            /** @var object{student_id: string, adjusted: int|string} $row */
            $off[$row->student_id] = (int) $row->adjusted;
        }

        $owed = [];
        foreach (FeeCharge::query()->selectRaw('student_id, sum(amount)::bigint as owed')->groupBy('student_id')->toBase()->get() as $row) {
            /** @var object{student_id: string, owed: int|string} $row */
            $net = Money::chhetrum((int) $row->owed)->minus(Money::chhetrum($off[$row->student_id] ?? 0));
            if (! $net->isZero()) {
                $owed[$row->student_id] = $net;
            }
        }

        return $owed;
    }

    /**
     * The adjustments in force: those reversing none, and reversed by none.
     *
     * @return Builder<FeeChargeAdjustment>
     */
    public static function inForce(): Builder
    {
        return FeeChargeAdjustment::query()->whereNull('fee_charge_adjustments.reverses_adjustment_id')
            ->whereNotExists(fn (QueryBuilder $reversal) => $reversal->selectRaw('1')->from('fee_charge_adjustments as r')
                ->whereColumn('r.reverses_adjustment_id', 'fee_charge_adjustments.id'));
    }
}

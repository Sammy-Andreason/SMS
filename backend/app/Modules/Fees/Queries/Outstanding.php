<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Models\FeeCharge;
use App\Platform\Money\Money;

/**
 * What is still owed on charges (design 3.6), always computed, never stored: a charge's amount less its adjustments
 * in force (C6, C10a) and its allocations in force (C7a). Until those tables land, a charge's outstanding is its
 * amount; each later task subtracts its own rows here.
 */
final class Outstanding
{
    /**
     * Every charge of $studentId with what is owed on it, by charge id.
     *
     * @return array<string, Money>
     */
    public static function forStudent(string $studentId): array
    {
        $owed = [];
        foreach (FeeCharge::query()->where('student_id', $studentId)->get(['id', 'amount']) as $charge) {
            $owed[$charge->id] = $charge->amount;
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
        $owed = [];
        foreach (FeeCharge::query()->selectRaw('student_id, sum(amount)::bigint as owed')->groupBy('student_id')->toBase()->get() as $row) {
            /** @var object{student_id: string, owed: int|string} $row */
            if ((int) $row->owed !== 0) {
                $owed[$row->student_id] = Money::chhetrum((int) $row->owed);
            }
        }

        return $owed;
    }
}

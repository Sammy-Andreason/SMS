<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Models\FeeDeposit;
use App\Platform\Money\Money;

/**
 * What the school holds of each student's security deposits (pilot plan B2.2a; spec 4.3): the deposits not voided,
 * received and opening alike. The releases (B2.4b, B2.5) are taken off here when they come: perStudent() the parts
 * that have posted (what the books hold, the tie of FeesSubledgerChecks), available() every part of a release that
 * holds (what a new release may still take). Plain reads; an Action asks them under the student's locks.
 */
final class DepositsHeld
{
    /** @return array<string, Money> by student id, only students holding something */
    public static function perStudent(): array
    {
        $held = [];
        foreach (FeeDeposit::query()->whereNull('voided_at')->groupBy('student_id')->selectRaw('student_id, sum(amount)::bigint as held')->get() as $row) {
            $chhetrum = $row->getAttribute('held');
            if (is_int($chhetrum) && $chhetrum !== 0) {
                $held[$row->student_id] = Money::chhetrum($chhetrum);
            }
        }

        return $held;
    }

    /** What $studentId holds that a release may still take. */
    public static function available(string $studentId): Money
    {
        return Money::chhetrum((int) FeeDeposit::query()->whereNull('voided_at')->where('student_id', $studentId)->sum('amount'));
    }
}

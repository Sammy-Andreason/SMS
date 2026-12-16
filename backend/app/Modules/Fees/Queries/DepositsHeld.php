<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Platform\Money\Money;

/**
 * What the school holds of each student's security deposits (pilot plan B2.2a, B2.4b; spec 4.3): the deposits not
 * voided, received and opening alike, less what releases take. Two figures:
 * - perStudent(): what the books hold, the tie of FeesSubledgerChecks: less the damages and fees parts of the releases
 *   approved or paid (P21 and P22 post on approval; DepositReleaseStatus::posted()), and the refund part of those paid
 *   (P20 posts when it is marked paid, B2.5).
 * - available(): what a new release may still take, and what a void must leave (VoidDeposit): less every part of the
 *   releases that hold (DepositReleaseStatus::holding(): requested, approved, paid). The trigger `fee_deposits_held`
 *   (Schema\DepositTriggers) sums the same.
 * Plain reads; an Action asks them under the student's locks.
 */
final class DepositsHeld
{
    /** @return array<string, Money> by student id, only students holding something */
    public static function perStudent(): array
    {
        $held = [];
        foreach (FeeDeposit::query()->whereNull('voided_at')->groupBy('student_id')->selectRaw('student_id, sum(amount)::bigint as held')->get() as $row) {
            $held[$row->student_id] = self::int($row->getAttribute('held'));
        }
        // A paid release's refund has left the books too (P20, B2.5).
        $released = FeeDepositRelease::query()->whereIn('status', array_column(DepositReleaseStatus::posted(), 'value'))
            ->groupBy('student_id')->selectRaw('student_id, sum(damages_amount + fees_amount + case when status = ? then refund_amount else 0 end)::bigint as released', [DepositReleaseStatus::Paid->value])->get();
        foreach ($released as $row) {
            $held[$row->student_id] = ($held[$row->student_id] ?? 0) - self::int($row->getAttribute('released'));
        }

        return array_map(Money::chhetrum(...), array_filter($held, fn (int $chhetrum): bool => $chhetrum !== 0));
    }

    /** What $studentId holds that a release may still take. */
    public static function available(string $studentId): Money
    {
        $deposits = self::int(FeeDeposit::query()->whereNull('voided_at')->where('student_id', $studentId)->sum('amount'));
        $released = self::int(FeeDepositRelease::query()->where('student_id', $studentId)->whereIn('status', DepositReleaseStatus::holdingValues())
            ->selectRaw('coalesce(sum(refund_amount + damages_amount + fees_amount), 0)::bigint as released')->value('released'));

        return Money::chhetrum($deposits - $released);
    }

    /** A sum as the database answers it (an integer, or its text). */
    private static function int(mixed $sum): int
    {
        return is_numeric($sum) ? (int) $sum : 0;
    }
}

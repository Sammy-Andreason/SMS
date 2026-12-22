<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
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
    /**
     * @param  list<string>|null  $studentIds  only these students (the student's fees tab asks for one); null: all
     * @return array<string, Money> by student id, only students holding something
     */
    public static function perStudent(?array $studentIds = null): array
    {
        $held = array_map(self::held(...), self::ledger($studentIds));

        return array_filter($held, fn (Money $amount): bool => ! $amount->isZero());
    }

    /**
     * What a student holds of their ledger() figures: what the books took in less what they gave out.
     *
     * @param  array{received: Money, released: Money}  $figures
     */
    public static function held(array $figures): Money
    {
        return $figures['received']->minusAllowingNegative($figures['released']);
    }

    /**
     * Each student who holds or ever held a deposit (one not voided), with what the books took in (`received`: the
     * deposits not voided) and gave out (`released`: the damages and fees parts of the releases approved or paid, P21
     * and P22, and the refund part of those paid, P20, B2.5): what perStudent() holds is the one less the other. The
     * "Security deposits held" report's rows (pilot plan B2.6).
     *
     * @param  list<string>|null  $studentIds  only these students; null: all
     * @return array<string, array{received: Money, released: Money}>
     */
    public static function ledger(?array $studentIds = null): array
    {
        $rows = [];
        $deposits = FeeDeposit::query()->whereNull('voided_at')->when($studentIds !== null, fn ($query) => $query->whereIn('student_id', $studentIds ?? []));
        foreach ($deposits->groupBy('student_id')->selectRaw('student_id, sum(amount)::bigint as held')->get() as $row) {
            $rows[$row->student_id] = ['received' => Money::chhetrum(self::int($row->getAttribute('held'))), 'released' => Money::zero()];
        }
        // A paid release's refund has left the books too (P20, B2.5).
        $released = FeeDepositRelease::query()->whereIn('status', DepositReleaseStatus::postedValues())->when($studentIds !== null, fn ($query) => $query->whereIn('student_id', $studentIds ?? []))
            ->groupBy('student_id')->selectRaw('student_id, sum(damages_amount + fees_amount + case when status = ? then refund_amount else 0 end)::bigint as released', [DepositReleaseStatus::Paid->value])->get();
        foreach ($released as $row) {
            $rows[$row->student_id] ??= ['received' => Money::zero(), 'released' => Money::zero()];
            $rows[$row->student_id]['released'] = Money::chhetrum(self::int($row->getAttribute('released')));
        }

        return $rows;
    }

    /**
     * The students with an active enrolment and no deposit (none, or every one voided): the "no deposit yet" list of
     * the "Security deposits held" report (pilot plan B2.6), in no order (the report orders its rows).
     *
     * @return list<string> student ids
     */
    public static function activeWithNone(): array
    {
        return array_values(Enrolment::query()->where('status', EnrolmentStatus::Active)
            ->whereNotIn('student_id', FeeDeposit::query()->whereNull('voided_at')->select('student_id'))
            ->distinct()->pluck('student_id')->map(fn (mixed $id): string => is_string($id) ? $id : '')->all());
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

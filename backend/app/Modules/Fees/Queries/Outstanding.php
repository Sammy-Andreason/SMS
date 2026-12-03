<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\OpenCharge;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What is still owed on charges, and what is held in advance (design 3.6), always computed, never stored: a charge's
 * amount less its adjustments in force (C6, C10a: those that reverse none and that none reverses) and its allocations
 * in force (C7a: those that release none and that none releases); a payment line's amount less its allocations in
 * force (refunds join in C10b). The settlement triggers sum the same (Schema\SettlementTriggers).
 */
final class Outstanding
{
    /**
     * What is owed on each of $charges (already loaded), by charge id, in one read.
     *
     * @param  iterable<FeeCharge>  $charges
     * @return array<string, Money>
     */
    public static function of(iterable $charges): array
    {
        $ids = [];
        foreach ($charges as $charge) {
            $ids[] = $charge->id;
        }
        if ($ids === []) {
            return [];
        }

        $owed = [];
        foreach (self::owed()->whereIn('fee_charges.id', $ids)->addSelect('fee_charges.id')->toBase()->get() as $row) {
            /** @var object{id: string, owed: int|string} $row */
            $owed[$row->id] = Money::chhetrum((int) $row->owed);
        }

        return $owed;
    }

    /**
     * Each of $studentIds' charges with something still owed, by student id, as the Allocator takes them: due day,
     * head position and outstanding; only the open ones are read. Read under the caller's fee enrolment locks, it is
     * what is owed now.
     *
     * @param  list<string>  $studentIds
     * @return array<string, list<OpenCharge>>
     */
    public static function openCharges(array $studentIds): array
    {
        $rows = DB::query()->fromSub(
            self::owed()->whereIn('fee_charges.student_id', $studentIds)->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
                ->addSelect('fee_charges.id', 'fee_charges.student_id', 'fee_charges.due_on', 'fee_heads.position'),
            'o',
        )->where('owed', '>', 0)->orderBy('id')->get();

        $open = [];
        foreach ($rows as $row) {
            /** @var object{id: string, student_id: string, due_on: string, position: int|string, owed: int|string} $row */
            $open[$row->student_id][] = new OpenCharge($row->id, CarbonImmutable::parse($row->due_on), (int) $row->position, Money::chhetrum((int) $row->owed));
        }

        return $open;
    }

    /**
     * What each student owes over all their charges, by student id; those owing nothing left out.
     *
     * @return array<string, Money>
     */
    public static function perStudent(): array
    {
        $rows = DB::query()->fromSub(self::owed()->addSelect('fee_charges.student_id'), 'o')
            ->selectRaw('student_id, sum(owed)::bigint as amount')->groupBy('student_id')->get();

        return self::nonZero($rows);
    }

    /**
     * What each student holds in advance (D16): their payment lines less those lines' allocations in force, by
     * student id; those holding nothing left out. The voids of C9 and the refunds of C10b change it as they land.
     *
     * @return array<string, Money>
     */
    public static function advancePerStudent(): array
    {
        $rows = FeePaymentLine::query()->leftJoinSub(self::allocatedPerLine(), 'p', 'p.fee_payment_line_id', '=', 'fee_payment_lines.id')
            ->selectRaw('fee_payment_lines.student_id, sum(fee_payment_lines.amount - coalesce(p.allocated, 0))::bigint as amount')
            ->groupBy('fee_payment_lines.student_id')->toBase()->get();

        return self::nonZero($rows);
    }

    /**
     * The one statement of what is owed on a charge, as SQL: each charge (`fee_charges`) with `owed`, its amount less
     * its adjustments in force and its allocations in force (SettlementTriggers sums the same). Callers add the
     * columns they need and filter it.
     *
     * @return Builder<FeeCharge>
     */
    public static function owed(): Builder
    {
        $adjusted = self::inForce()->selectRaw('fee_charge_adjustments.fee_charge_id, sum(fee_charge_adjustments.amount) as adjusted')
            ->groupBy('fee_charge_adjustments.fee_charge_id');
        $allocated = self::allocationsInForce()->selectRaw('fee_allocations.fee_charge_id, sum(fee_allocations.amount) as allocated')
            ->groupBy('fee_allocations.fee_charge_id');

        return FeeCharge::query()->leftJoinSub($adjusted, 'a', 'a.fee_charge_id', '=', 'fee_charges.id')
            ->leftJoinSub($allocated, 'p', 'p.fee_charge_id', '=', 'fee_charges.id')
            ->selectRaw('(fee_charges.amount - coalesce(a.adjusted, 0) - coalesce(p.allocated, 0))::bigint as owed');
    }

    /**
     * Each payment line's allocations in force, summed (`fee_payment_line_id`, `allocated`): what of the line is on
     * charges; the rest is advance.
     *
     * @return Builder<FeeAllocation>
     */
    public static function allocatedPerLine(): Builder
    {
        return self::allocationsInForce()->selectRaw('fee_allocations.fee_payment_line_id, sum(fee_allocations.amount) as allocated')
            ->groupBy('fee_allocations.fee_payment_line_id');
    }

    /**
     * The adjustments in force: those reversing none, and reversed by none. The one PHP statement of it:
     * SettlementTriggers writes the same in SQL, and the two are changed together.
     *
     * @return Builder<FeeChargeAdjustment>
     */
    public static function inForce(): Builder
    {
        return FeeChargeAdjustment::query()->whereNull('fee_charge_adjustments.reverses_adjustment_id')
            ->whereNotExists(fn (QueryBuilder $reversal) => $reversal->selectRaw('1')->from('fee_charge_adjustments as r')
                ->whereColumn('r.reverses_adjustment_id', 'fee_charge_adjustments.id'));
    }

    /**
     * The allocations in force: those releasing none, and released by none. As inForce(), SettlementTriggers writes
     * the same in SQL.
     *
     * @return Builder<FeeAllocation>
     */
    public static function allocationsInForce(): Builder
    {
        return FeeAllocation::query()->whereNull('fee_allocations.releases_allocation_id')
            ->whereNotExists(fn (QueryBuilder $release) => $release->selectRaw('1')->from('fee_allocations as r')
                ->whereColumn('r.releases_allocation_id', 'fee_allocations.id'));
    }

    /**
     * Each row's `amount` (chhetrum) as Money by its `student_id`, those at nothing left out.
     *
     * @param  iterable<mixed>  $rows
     * @return array<string, Money>
     */
    private static function nonZero(iterable $rows): array
    {
        $amounts = [];
        foreach ($rows as $row) {
            /** @var object{student_id: string, amount: int|string} $row */
            $chhetrum = (int) $row->amount;
            if ($chhetrum !== 0) {
                $amounts[$row->student_id] = Money::chhetrum($chhetrum);
            }
        }

        return $amounts;
    }
}

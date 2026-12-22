<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\Input\PlanDiscountFacts;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\AllocationReleased;
use App\Modules\Fees\Posting\PlanDiscountGiven;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * A charge's plan discount made right (pilot plan F2.2, F2.3; spec 6.1; R28, R31, R32, R48): for each of $chargeIds
 * with an offer, its facts read (Queries\Outstanding::planDiscountFacts(), the one statement of in-time money) and
 * Calculation\PlanDiscountRule asked whether the discount should be in force. Should be and is not: one
 * `plan_discount` adjustment of the offer's amount, effective $on, by $userId or, with nobody signed in, the clerk who
 * recorded the newest payment allocated to it; P23 posted on $on; `fees.discount.given` written. Is and should not be
 * (the money that earned it voided or released, F2.3): takeBack(), the adjustment reversed through
 * ReverseAdjustment::reverseWithin() (its P23 mirrored) on $on or, when that is before the discount's own day, on
 * that day; `fees.discount.taken_back` written. Nobody approves either (R48). So one call makes a charge right in
 * either direction. Returns how many it changed.
 *
 * Its callers: RecordPayment (after its P6) and ApplyAdvance (after its P8s) through handleForStudents(), on the
 * charges they placed money on and every charge of their students with an offer (F2.2 review I1); VoidPayment (its take-backs planned with
 * its reversals, its gives on its last day) and ReleaseAllocation::handle() (today, after its P9), never the inner
 * ReleaseAllocation::release() a cancellation calls (the cancellation takes the discount back as a planned step,
 * CancelCharge, through takeBack()); ReissueCancelledMonths (today, after its re-issue: a re-issue that reverses a
 * settlement and cancels nothing again leaves the charge as it was, R181). A write-off never meets a discount in
 * force: it is refused as stale first (ruling C-17, R215).
 *
 * It checks no permission and opens no transaction: it runs inside the caller's, under the caller's locks (the
 * students' fee enrolments, design 5.5 step 4, so the facts it reads hold), with $on's month held open by the caller
 * (step 7). It takes no lock of its own: the Poster's month share lock and the journal number are the caller's month
 * and counter again.
 */
final readonly class SettlePlanDiscount
{
    public const string AUDIT = 'fees.discount.given';

    public const string TAKEN_BACK = 'fees.discount.taken_back';

    /** The audit of a rebalance (final review B, M5): other payments' money released and put back on the charge. */
    public const string SURPLUS_MOVED = 'fees.discount.surplus_moved';

    public function __construct(private Poster $poster, private AuditWriter $audit, private ReverseAdjustment $reverse) {}

    /** @param  list<string>  $chargeIds */
    public function handle(array $chargeIds, CarbonImmutable $on, ?string $userId = null): int
    {
        Transactions::requireTransaction('SettlePlanDiscount::handle()');
        $chargeIds = array_values(array_unique($chargeIds));
        sort($chargeIds);

        $changed = 0;
        $all = Outstanding::planDiscountFacts($chargeIds);
        // The charges (each audit's subject) and their heads (a discount's concession account) read once, not per charge.
        $charges = $all === [] ? [] : FeeCharge::query()->whereKey(array_keys($all))->get()->keyBy('id')->all();
        $heads = $all === [] ? [] : FeeHead::query()->whereKey(array_values(array_unique(array_map(fn (PlanDiscountFacts $facts): string => $facts->headId, $all))))->get(['id', 'concession_account_id'])->keyBy('id')->all();
        foreach ($all as $facts) {
            $due = $facts->shouldBeInForce();
            if ($facts->discounted && ! $due) {
                $discount = self::inForce($facts->chargeId);
                $this->takeBack($discount, $on->max($discount->effective_on), $userId ?? $discount->by_user_id, $charges[$facts->chargeId] ?? null);
                $changed++;
            } elseif (! $facts->discounted && $due && $facts->offer !== null) {
                $this->give($facts, $facts->offer, $on, $userId ?? self::recorder($facts->chargeId), $charges[$facts->chargeId] ?? null, $heads[$facts->headId] ?? null);
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * handle() on the charges $placed money went on and every charge of $studentIds with an offer (offeredTo()): what a
     * payment or an advance pass settles, so a charge whose in-time money reached its net price by another change is
     * given its discount too. handle() sorts and de-duplicates the union.
     *
     * @param  list<string>  $studentIds
     * @param  list<string>  $placed
     */
    public function handleForStudents(array $studentIds, array $placed, CarbonImmutable $on, ?string $userId = null): int
    {
        return $this->handle([...self::offeredTo($studentIds), ...$placed], $on, $userId);
    }

    /**
     * $discount reversed (ReverseAdjustment::reverseWithin(): its row and the mirror of its P23) on $on, by $userId,
     * and `fees.discount.taken_back` written. $on is never before the discount's own day (LedgerPoster refuses that)
     * and its month is the caller's, locked. $charge: the discount's charge when the caller has read it already.
     * Returns the reversing row.
     */
    public function takeBack(FeeChargeAdjustment $discount, CarbonImmutable $on, string $userId, ?FeeCharge $charge = null): FeeChargeAdjustment
    {
        if ($discount->kind !== AdjustmentKind::PlanDiscount) {
            throw new LogicException('Only a plan discount is taken back.');
        }
        $reversal = $this->reverse->reverseWithin($discount, $on, (string) __('fees.discount.taken_back'), $userId);
        $this->audit->record(self::TAKEN_BACK, $charge ?? FeeCharge::query()->findOrFail($discount->fee_charge_id), after: [
            'adjustment' => $discount->id, 'reversal' => $reversal->id, 'amount' => $discount->amount->chhetrum, 'effective_on' => $on->toDateString(),
        ]);

        return $reversal;
    }

    /**
     * What a void or a release by hand will do to plan discounts once $releasing (its allocations in force, on
     * $chargeIds) are out of force, worked out before it writes, under its step-4 locks (so the facts hold): `takeBack`, the discounts in
     * force the rule no longer allows; `rebalance`, by charge id, the allocations in force to release (newest first) on
     * a charge with a live offer whose in-time money is past its net price and has no late money on it (R172 placed
     * in-time money past the net price while late money stood; that money gone, the surplus goes back to advance and
     * the discount is given: rebalance()).
     *
     * @param  list<string>  $chargeIds
     * @param  list<string>  $releasing
     * @return array{takeBack: list<FeeChargeAdjustment>, rebalance: array<string, list<FeeAllocation>>}
     */
    public static function afterRelease(array $chargeIds, array $releasing): array
    {
        $takeBack = [];
        $overs = [];
        foreach (Outstanding::planDiscountFacts(array_values(array_unique($chargeIds)), $releasing) as $id => $facts) {
            if ($facts->discounted && ! $facts->shouldBeInForce()) {
                $takeBack[] = self::inForce($id);

                continue;
            }
            $over = self::over($facts);
            if ($over->isPositive()) {
                $overs[$id] = $over;
            }
        }
        // The over charges' allocations in force, newest first, in one read.
        $inForce = [];
        if ($overs !== []) {
            foreach (Outstanding::allocationsInForce()->whereIn('fee_allocations.fee_charge_id', array_map(strval(...), array_keys($overs)))->whereNotIn('fee_allocations.id', $releasing)->orderByDesc('fee_allocations.id')->get() as $allocation) {
                $inForce[$allocation->fee_charge_id][] = $allocation;
            }
        }
        $rebalance = [];
        foreach ($overs as $id => $over) {
            $release = [];
            foreach ($inForce[$id] ?? [] as $allocation) {
                if (! $over->isPositive()) {
                    break;
                }
                $release[] = $allocation;
                $over = $over->minusAllowingNegative($allocation->amount);
            }
            $rebalance[$id] = $release;
        }

        return ['takeBack' => $takeBack, 'rebalance' => $rebalance];
    }

    /**
     * On $chargeId, each of $allocations released (a releasing row, P9) on $on, then put back on the charge from the
     * same lines, in that order, up to what leaves room for the discount (P8): afterRelease()'s rebalance, done by a
     * void after its reversals and by ReleaseAllocation::handle() after its P9. Under the caller's locks ($allocations'
     * payments locked with its own, step 6) and $on's month. `fees.discount.surplus_moved` written (final review B, M5:
     * a holder of fees.payment.void alone moves other payments' money here, R183).
     *
     * @param  list<FeeAllocation>  $allocations
     */
    public function rebalance(string $chargeId, array $allocations, CarbonImmutable $on, string $userId): void
    {
        $charge = FeeCharge::query()->findOrFail($chargeId);
        $released = Money::zero();
        foreach ($allocations as $allocation) {
            $release = FeeAllocation::releasing($allocation, $on, $userId);
            $this->poster->post(AllocationReleased::request($release->id, $charge->student_id, $allocation->amount, $on, (string) __('fees.discount.surplus_journal', ['charge' => $charge->description])));
            $released = $released->plus($allocation->amount);
        }
        $facts = Outstanding::planDiscountFacts([$chargeId])[$chargeId] ?? throw new LogicException('A rebalanced charge has an offer.');
        $putBack = Money::zero();
        $room = $facts->owed()->minusAllowingNegative($facts->offer ?? Money::zero());
        foreach ($allocations as $allocation) {
            $amount = $allocation->amount->min($room);
            if (! $amount->isPositive()) {
                break;
            }
            $back = FeeAllocation::query()->create(['fee_payment_line_id' => $allocation->fee_payment_line_id, 'fee_charge_id' => $chargeId, 'amount' => $amount, 'allocated_on' => $on->toDateString(), 'at_receipt' => false, 'by_user_id' => $userId]);
            $this->poster->post(AdvanceApplied::request($back->id, $charge->student_id, $amount, $on, (string) __('fees.advance.journal', ['charge' => $charge->description])));
            $room = $room->minus($amount);
            $putBack = $putBack->plus($amount);
        }
        $this->audit->record(self::SURPLUS_MOVED, $charge, after: [
            'allocations' => array_map(fn (FeeAllocation $allocation): string => $allocation->id, $allocations),
            'released' => $released->chhetrum, 'put_back' => $putBack->chhetrum, 'effective_on' => $on->toDateString(),
        ]);
    }

    /**
     * The charges of $studentIds that carry a plan discount offer, by id (F2.2 review I1): a caller settles them all,
     * not only those it placed money on, so a charge whose in-time money reached its net price by another change (a
     * void or a release of late money) is given its discount at the student's next payment or advance pass rather
     * than left owing what no money may be placed on.
     *
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    private static function offeredTo(array $studentIds): array
    {
        return $studentIds === [] ? [] : self::offered(FeeCharge::query()->whereIn('student_id', $studentIds));
    }

    /**
     * Of $chargeIds, those that carry a plan discount offer, in id order: the only ones a void can move money on or give
     * a discount to after its reversals.
     *
     * @param  list<string>  $chargeIds
     * @return list<string>
     */
    public static function offeredAmong(array $chargeIds): array
    {
        return self::offered(FeeCharge::query()->whereKey($chargeIds));
    }

    /**
     * The payments whose money $allocations (afterRelease()'s rebalance) moves: the caller locks them with its own, in
     * id order (FeeEnrolmentLocks::payments(), step 6), before the rebalance writes.
     *
     * @param  list<FeeAllocation>  $allocations
     * @return list<string>
     */
    public static function paymentsOf(array $allocations): array
    {
        return array_values(FeePaymentLine::query()->whereIn('id', array_map(fn (FeeAllocation $a): string => $a->fee_payment_line_id, $allocations))->get(['fee_payment_id'])
            ->map(fn (FeePaymentLine $line): string => $line->fee_payment_id)->all());
    }

    /**
     * @param  Builder<FeeCharge>  $charges
     * @return list<string>
     */
    private static function offered(Builder $charges): array
    {
        return array_values($charges->whereNotNull('plan_discount_amount')->orderBy('id')->get(['id'])->map(fn (FeeCharge $charge): string => $charge->id)->all());
    }

    /**
     * How far a charge with a live offer, its in-time money at or past its net price and no late money on it, is over
     * its amount with the discount: what must go back to advance for it to be given. Nothing otherwise.
     */
    private static function over(PlanDiscountFacts $facts): Money
    {
        if (! $facts->live() || $facts->offer === null || ! $facts->allocated->equals($facts->inTimePaid)
            || $facts->inTimePaid->compare($facts->netPrice()) < 0) {
            return Money::zero();
        }

        return $facts->overAmount()->max(Money::zero());
    }

    private static function inForce(string $chargeId): FeeChargeAdjustment
    {
        return Outstanding::inForce()->where('fee_charge_adjustments.fee_charge_id', $chargeId)->where('fee_charge_adjustments.kind', AdjustmentKind::PlanDiscount)->sole();
    }

    private function give(PlanDiscountFacts $facts, Money $offer, CarbonImmutable $on, string $userId, ?FeeCharge $charge, ?FeeHead $head): void
    {
        $adjustment = FeeChargeAdjustment::record($facts->chargeId, AdjustmentKind::PlanDiscount, $offer, $on, (string) __('fees.adjustment.kind.plan_discount'), $userId);
        $head ??= FeeHead::query()->whereKey($facts->headId)->firstOrFail(['id', 'concession_account_id']);
        $this->poster->post(PlanDiscountGiven::request($adjustment->id, $facts->studentId, $head->concession_account_id, $offer, $on,
            (string) __('fees.discount.journal', ['charge' => $facts->description])));
        $this->audit->record(self::AUDIT, $charge ?? FeeCharge::query()->findOrFail($facts->chargeId), after: [
            'adjustment' => $adjustment->id, 'amount' => $offer->chhetrum, 'effective_on' => $on->toDateString(),
            'by' => $facts->offerBy?->toDateString(), 'in_time' => $facts->inTimePaid->chhetrum,
        ]);
    }

    /** The clerk who recorded the newest payment with money on the charge in force (a job has nobody signed in). */
    private static function recorder(string $chargeId): string
    {
        $recorder = FeePayment::query()->whereIn('id', Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $chargeId)
            ->join('fee_payment_lines', 'fee_payment_lines.id', '=', 'fee_allocations.fee_payment_line_id')->select('fee_payment_lines.fee_payment_id'))
            ->orderByDesc('id')->value('recorded_by_user_id');

        return is_string($recorder) ? $recorder : throw new LogicException('A plan discount was earned with no payment on the charge.');
    }
}

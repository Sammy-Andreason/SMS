<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CancellationPlan;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\People\Models\Enrolment;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Moves a family to the yearly plan after instalments of the year were charged (accountant answers round 2, review
 * I1; rulings R289 to R292). The pilot charges everyone the first instalment on 3 March, and a parent then pays the
 * whole year in March: a plan applies only from a month not yet charged (D6), so without this the family could not
 * earn the yearly discount on the months already charged.
 *
 * Open only at a school with a fixed last day for its pay-in-time discount, and only to the yearly plan (open()).
 * SetFeePlan and SetPlanForMany come here when the month asked is already charged. In the caller's transaction:
 *
 * 1. Every plan charge of the enrolment from the schedule must start at or after the month asked (the year is charged
 *    whole from it), and the plan in force for that month must not be yearly already: otherwise the plan change's
 *    own refusal (`from_month`, `fees.enrolment.month_charged`: a year on the yearly plan stays yearly, R270).
 * 2. Every such charge must be untouched: nothing allocated to it in force, no cancellation, write-off or plan
 *    discount in force, no request waiting. Otherwise `from_month`, `fees.enrolment.yearly_needs_unpaid`, which says
 *    what the office does instead. Concessions written with a charge do not count as touching it.
 * 3. The plan row of the month is made yearly, and so is every later row, so the year stays whole.
 * 4. Each charge is cancelled in full, today (CancelCharge::apply(): its concessions reversed, then P4), with no
 *    request to the principal though today may be past its issue month: nothing is paid on it, and its months are
 *    charged again in the same transaction, so the family is charged no less (R290).
 * 5. The enrolment is charged again as of today with the cancelled charges left out (GenerateDues::rechargeLocked():
 *    P1 for the year, its concessions written afresh, P3, and the offer of the school's last day; the charges marked
 *    `replaces_cancelled`; any advance the student holds applied, and a discount earned by it given). Nothing charged
 *    (the yearly row's issue day is not reached, or today is in no open month): `from_month`,
 *    `fees.enrolment.yearly_not_charged`, and nothing is changed.
 *
 * It needs fees.enrolment.manage (the caller's check) and fees.charge.adjust or fees.cancellation.approve (the
 * cancellation's own). Lock order (design 5.5), taken by the caller before it comes here: the students FOR KEY SHARE
 * and the People enrolments FOR SHARE (lockFirst()), then every fee enrolment of the students FOR UPDATE; then here
 * the month (the cancellation's), and the journal numbers. Nothing paid is released, so no payment is locked by the
 * cancellation; the re-charge locks the payments that hold the student's advance, as dues generation does.
 */
final readonly class MoveToYearlyPlan
{
    use ChangesFeeEnrolment;

    public function __construct(private SchoolClock $clock, private CancelCharge $cancel, private GenerateDues $dues) {}

    /** Whether a change to $plan may charge the year whole in place of unpaid instalments at this school. */
    public static function open(FeePlan $plan): bool
    {
        return $plan === FeePlan::Annual && PlanDiscountLastDay::stored() !== null;
    }

    /**
     * The first locks of the order above, before any fee enrolment is made or locked: the students of $enrolments FOR
     * KEY SHARE, then the enrolments FOR SHARE, each in id order.
     *
     * @param  Collection<int, Enrolment>  $enrolments
     */
    public static function lockFirst(Collection $enrolments): void
    {
        Transactions::requireTransaction('MoveToYearlyPlan::lockFirst()');
        FeeEnrolmentLocks::students(array_values(array_unique($enrolments->map(fn (Enrolment $enrolment): string => $enrolment->student_id)->all())));
        Enrolment::query()->whereKey($enrolments->modelKeys())->orderBy('id')->sharedLock()->get(['id']);
    }

    /**
     * The move for $enrolment (its academic year loaded on demand), whose fee enrolment $locked the caller holds FOR
     * UPDATE with every other fee enrolment of the student, from $fromMonth (a first of month, already charged).
     */
    public function handle(Enrolment $enrolment, FeeEnrolment $locked, CarbonImmutable $fromMonth, string $userId): void
    {
        Transactions::requireTransaction('MoveToYearlyPlan::handle()');
        $month = max($fromMonth, $locked->billing_from)->toDateString();
        $charges = FeeCharge::query()->where('enrolment_id', $locked->enrolment_id)->where('source', ChargeSource::Schedule)->where('basis', FeeBasis::Plan)->orderBy('id')->get();
        $rows = FeeEnrolmentPlan::query()->where('fee_enrolment_id', $locked->id)->orderBy('effective_from')->get();
        $inForce = $rows->last(fn (FeeEnrolmentPlan $row): bool => $row->effective_from->toDateString() <= $month) ?? $rows->first();
        if ($charges->isEmpty() || $inForce?->plan === FeePlan::Annual
            || $charges->contains(fn (FeeCharge $charge): bool => $charge->covers_from === null || $charge->covers_from->toDateString() < $month)) {
            throw new FieldError('from_month', 'fees.enrolment.month_charged');
        }

        $facts = ChargeFactsReader::factsOf($charges);
        foreach ($charges as $charge) {
            if (! self::untouched($facts[$charge->id]) || ChargeFactsReader::openRequest($charge) !== null) {
                throw new FieldError('from_month', 'fees.enrolment.yearly_needs_unpaid');
            }
        }

        $row = $rows->first(fn (FeeEnrolmentPlan $row): bool => $row->effective_from->toDateString() === $month)
            ?? new FeeEnrolmentPlan(['fee_enrolment_id' => $locked->id, 'effective_from' => $month]);
        foreach ([$row, ...$rows->filter(fn (FeeEnrolmentPlan $later): bool => $later->effective_from->toDateString() > $month)->all()] as $change) {
            $change->plan = FeePlan::Annual;
            $change->save();
        }

        $reason = (string) __('fees.enrolment.yearly_reason');
        foreach ($charges as $charge) {
            $this->cancel->apply($charge, CancellationPlan::for($facts[$charge->id], null, null), $reason, $userId);
        }
        $made = $this->dues->rechargeLocked($enrolment->loadMissing('academicYear'), $locked, array_values($charges->map(fn (FeeCharge $charge): string => $charge->id)->all()), $this->clock->today());
        if ($made->charges === 0) {
            throw new FieldError('from_month', 'fees.enrolment.yearly_not_charged');
        }

        self::confirm($locked, $userId);
    }

    /** Whether nothing is paid on the charge and nothing but concessions has been taken off it. */
    private static function untouched(ChargeFacts $facts): bool
    {
        return $facts->allocations === []
            && ! array_any($facts->adjustments, fn (InForceAdjustment $adjustment): bool => $adjustment->kind !== AdjustmentKind::Concession);
    }
}

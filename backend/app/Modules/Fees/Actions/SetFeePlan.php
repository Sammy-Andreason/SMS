<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Support\CalendarPlans;
use App\Modules\People\Models\Enrolment;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Puts a student on $plan from $fromMonth (design 3.5, D6): the plan row of that month is written (made, or its
 * plan changed), so the plan is in force from that month until the next row's month. Rows of earlier months stay,
 * and so does a row of a later month: it still takes over from its own month. A month before the first billed one
 * is taken as the first billed month (the plan from the student's start). The months already charged keep their
 * charges; generation (C5) charges the rest under the plan in force.
 *
 * Refused: a month that is not a first of month (`from_month`, `fees.enrolment.not_first_of_month`), is after the
 * billing period (`from_month`, `fees.enrolment.month_after_period`), or is already charged for a plan head
 * (`from_month`, `fees.enrolment.month_charged`, D6; the month as taken, from the first billed one), and a plan the
 * enrolment's year has no fee calendar rows of (`plan`, `fees.enrolment.plan_not_in_calendar`, naming the year and
 * the plan: AddPlanToCalendar adds them; pilot plan R41), which would bill the student nothing. Needs
 * fees.enrolment.manage. In one transaction: the enrolment's fee enrolment, made with the defaults if it has none
 * (EnsureFeeEnrolment), locked FOR UPDATE, changed and confirmed (confirmed_by_user_id); a refusal makes nothing.
 * Once it commits, the enrolment's dues are generated (GenerateDues, after commit).
 */
final readonly class SetFeePlan
{
    use ChangesFeeEnrolment;

    public function __construct(private CurrentSchool $current, private EnsureFeeEnrolment $ensure) {}

    public function handle(Enrolment $enrolment, FeePlan $plan, CarbonImmutable $fromMonth): void
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::ENROLMENT)->userId;
        $fromMonth = self::firstOfMonth($fromMonth, 'from_month');

        Transactions::run(function () use ($enrolment, $plan, $fromMonth, $userId): void {
            $locked = self::lockFeeEnrolment($this->ensure->handle($enrolment));
            // R41: a plan the year's calendar has no rows of would bill nothing, silently.
            if (! CalendarPlans::has($enrolment->academic_year_id, $plan)) {
                throw new FieldError('plan', 'fees.enrolment.plan_not_in_calendar', CalendarPlans::replace($enrolment->academic_year_id, $plan));
            }
            self::applyLocked($locked, $plan, $fromMonth, $userId, self::planCovers([$locked->enrolment_id])[$locked->enrolment_id] ?? []);
        });
    }

    /**
     * The months each enrolment's plan charges cover, as [first, last] days, read under the fee enrolments' locks
     * (every charge of an enrolment is made under its lock): one read for a batch.
     *
     * @param  list<string>  $enrolmentIds
     * @return array<string, list<array{string, string}>>
     */
    public static function planCovers(array $enrolmentIds): array
    {
        $covers = [];
        foreach (FeeCharge::query()->whereIn('enrolment_id', $enrolmentIds)->where('basis', FeeBasis::Plan)->get(['enrolment_id', 'covers_from', 'covers_to']) as $charge) {
            if ($charge->covers_from !== null && $charge->covers_to !== null) {
                $covers[$charge->enrolment_id][] = [$charge->covers_from->toDateString(), $charge->covers_to->toDateString()];
            }
        }

        return $covers;
    }

    /**
     * The change on a fee enrolment the caller holds FOR UPDATE, with $fromMonth a first of month and the
     * permission checked (SetPlanForMany, which locks every row of its batch first), given the months its plan
     * charges cover (planCovers).
     *
     * @param  list<array{string, string}>  $covers
     */
    public static function applyLocked(FeeEnrolment $locked, FeePlan $plan, CarbonImmutable $fromMonth, string $userId, array $covers): void
    {
        if ($fromMonth->greaterThan($locked->billing_to)) {
            throw new FieldError('from_month', 'fees.enrolment.month_after_period');
        }
        $month = max($fromMonth, $locked->billing_from)->toDateString();
        // D6: a plan applies to months not yet charged.
        if (array_any($covers, fn (array $cover): bool => $cover[0] <= $month && $cover[1] >= $month)) {
            throw new FieldError('from_month', 'fees.enrolment.month_charged');
        }

        $row = FeeEnrolmentPlan::query()->where('fee_enrolment_id', $locked->id)->where('effective_from', $month)->first()
            ?? new FeeEnrolmentPlan(['fee_enrolment_id' => $locked->id, 'effective_from' => $month]);
        $row->plan = $plan;
        $row->save();

        self::confirm($locked, $userId);
    }
}

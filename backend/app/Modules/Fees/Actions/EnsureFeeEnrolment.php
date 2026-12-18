<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\FeeMonths;
use App\Modules\Fees\Support\CalendarPlans;
use App\Modules\Fees\Support\FeeEnrolmentMonths;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;

/**
 * The enrolment's fee enrolment, made the first time it is needed, with the defaults (design 3.5): billed the
 * year's fee months (Queries\FeeMonths), from no earlier than the month the student joined and no earlier than the
 * fees start month (D53), to the year's last fee month, full year (D7), on the school's default plan
 * (`fees.default_plan`, monthly, D5) from the first billed month. When no fee month is left, the year's last month
 * marked not billed (Support\FeeEnrolmentMonths). Idempotent: an enrolment that has one gets it back unchanged.
 *
 * People never calls this. Every Action that changes a student's fees or money calls it inside its own
 * transaction, after checking its own input, so a refusal makes nothing (C5b's generation does the same for each
 * active enrolment). It checks no permission and confirms nothing (confirmed_by_user_id stays null: the defaults),
 * so a job may run it.
 *
 * The first fee enrolment freezes the fees start month (ruling C1), which it bakes into billing_from. While no fee
 * enrolment exists, a new one is made under the school's fees-start lock (which SwitchFeesOn takes before it asks
 * whether the month is frozen), with the month read afresh under it. Once one exists the freeze is for good, so a
 * new one takes only the enrolment's own creation lock (taken on both paths, after fees-start): two at once make
 * one. One that exists is returned with no lock at all.
 *
 * Refused for a void enrolment (`enrolment`, `fees.enrolment.void`: it counts for nothing, O12), before the
 * enrolment's year has a fee calendar (`calendar`, `fees.calendar.missing`: no billing period yet), and before fees
 * are started (`form`, `fees.start.not_started`: no start month), and when the school's default plan
 * (`fees.default_plan`) has no rows in the year's calendar (`plan`, `fees.enrolment.plan_not_in_calendar`: it would
 * bill nothing; pilot plan R41, AddPlanToCalendar adds them).
 */
final readonly class EnsureFeeEnrolment
{
    public function __construct(private CurrentSchool $current, private Settings $settings) {}

    public function handle(Enrolment $enrolment): FeeEnrolment
    {
        $school = $this->current->require();

        return Transactions::run(function () use ($enrolment, $school): FeeEnrolment {
            $existing = self::existing($enrolment);
            if ($existing !== null) {
                return $existing;
            }

            if (! FeeEnrolment::query()->exists()) {
                FeeEnrolmentLocks::feesStart($school->id);
            }
            FeeEnrolmentLocks::creation($enrolment->id);
            // Under the lock: one made by a run that held it first is found, not made twice.
            $existing = self::existing($enrolment);
            if ($existing !== null) {
                return $existing;
            }

            $enrolment = Enrolment::query()->findOrFail($enrolment->id);
            if ($enrolment->status === EnrolmentStatus::Void) {
                throw new FieldError('enrolment', 'fees.enrolment.void');
            }

            $feeMonths = FeeMonths::forYear(AcademicYear::query()->findOrFail($enrolment->academic_year_id));
            if ($feeMonths === []) {
                throw new FieldError('calendar', 'fees.calendar.missing');
            }

            // The start month as committed now (a correction that held the lock first is seen), not as remembered.
            $start = $this->settings->fresh(FeesStartState::START_MONTH)->dateOrNull(FeesStartState::START_MONTH)
                ?? throw new FieldError('form', 'fees.start.not_started');
            $period = FeeEnrolmentMonths::of($enrolment, $feeMonths, $start)->defaultPeriod();

            // R41: a default plan the year's calendar has no rows of would bill the student nothing, the once heads too.
            $plan = FeePlan::from($this->settings->string('fees.default_plan'));
            if (! CalendarPlans::has($enrolment->academic_year_id, $plan)) {
                throw new FieldError('plan', 'fees.enrolment.plan_not_in_calendar', CalendarPlans::replace($enrolment->academic_year_id, $plan));
            }

            $feeEnrolment = FeeEnrolment::query()->create([
                'enrolment_id' => $enrolment->id,
                'billing_from' => $period['from']->toDateString(),
                'billing_to' => $period['to']->toDateString(),
                'period_kind' => $period['kind'],
            ]);
            FeeEnrolmentPlan::query()->create([
                'fee_enrolment_id' => $feeEnrolment->id,
                'plan' => $plan,
                'effective_from' => $period['from']->toDateString(),
            ]);

            return $feeEnrolment;
        });
    }

    /**
     * One of this Action's refusals said as its caller says it (simplify C15 #7), the one map every caller uses: $as
     * maps its message keys (`fees.calendar.missing`, `fees.start.not_started`, `fees.enrolment.void`) to the caller's
     * own; a default plan the year cannot bill (`fees.enrolment.plan_not_in_calendar`, R41) not in $as is said in the
     * same words on $field, the caller's student (or enrolment) field, since no form has a `plan` field for it; any
     * other is $refused as it is.
     *
     * @param  array<string, FieldError>  $as
     */
    public static function refusedAs(FieldError $refused, array $as, string $field): FieldError
    {
        return $as[$refused->messageKey]
            ?? ($refused->messageKey === 'fees.enrolment.plan_not_in_calendar' ? new FieldError($field, 'fees.enrolment.plan_not_in_calendar', $refused->replace) : $refused);
    }

    private static function existing(Enrolment $enrolment): ?FeeEnrolment
    {
        return FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->first();
    }
}

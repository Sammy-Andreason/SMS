<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Support\CalendarPlans;
use App\Modules\People\Models\Enrolment;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The fee setup screen's "set plan for selected" (design 7.1): SetFeePlan for each of the enrolments, all of them or
 * none, in one transaction. Each enrolment's fee enrolment is made first where it has none (EnsureFeeEnrolment, in
 * student id order, then enrolment id: review I3), then every one is locked FOR UPDATE, in id order (design 5.5),
 * so two batches that share students never deadlock. A student whose billing starts after $fromMonth gets the plan
 * from their first billed month.
 *
 * Refused, making and changing nothing: no enrolment chosen (`form`, `fees.setup.none_selected`); an id that is not
 * one of the school's enrolments (`form`, `fees.setup.not_found`); a month that is not a first of month
 * (`from_month`, `fees.enrolment.not_first_of_month`) or comes after one student's billing period (`from_month`,
 * `fees.setup.month_after_period_for`, naming the student), or is already charged for one student (`from_month`,
 * `fees.setup.month_charged_for`, naming them, D6), or one student's year has no fee calendar rows of the plan
 * (`plan`, `fees.setup.plan_not_in_calendar_for`, naming the first in student id order; pilot plan R41). Needs
 * fees.enrolment.manage. Once it commits, each enrolment's
 * dues are generated (GenerateDues, after commit).
 *
 * To the yearly plan at a school with a fixed last day for its pay-in-time discount (MoveToYearlyPlan::open(); review
 * I1), a student whose month is already charged is moved by MoveToYearlyPlan (the unpaid instalments cancelled, the
 * year charged whole), or the batch is refused naming them: `from_month`, `fees.setup.yearly_needs_unpaid_for` or
 * `fees.setup.yearly_not_charged_for`. Such a batch takes the students' and the People enrolments' locks first, and
 * every fee enrolment of the students, as a settlement does.
 */
final readonly class SetPlanForMany
{
    use ChangesFeeEnrolment;

    public function __construct(private CurrentSchool $current, private EnsureFeeEnrolment $ensure, private MoveToYearlyPlan $yearly) {}

    /**
     * @param  list<string>  $enrolmentIds  People enrolments
     */
    public function handle(array $enrolmentIds, FeePlan $plan, CarbonImmutable $fromMonth): void
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::ENROLMENT)->userId;
        $ids = array_values(array_unique($enrolmentIds));
        if ($ids === []) {
            throw new FieldError('form', 'fees.setup.none_selected');
        }
        if (array_filter($ids, fn (string $id): bool => ! Str::isUuid($id)) !== []) {
            throw new FieldError('form', 'fees.setup.not_found');
        }
        $fromMonth = self::firstOfMonth($fromMonth, 'from_month');

        Transactions::run(function () use ($ids, $plan, $fromMonth, $userId): void {
            // In student id order, as RecordPayment and the opening import make theirs (phase C review I3): their
            // creation locks are taken in one order, so a batch and a siblings' payment never deadlock.
            $enrolments = Enrolment::query()->whereIn('id', $ids)->with('student')->orderBy('student_id')->orderBy('id')->get()->keyBy('id');
            if ($enrolments->count() !== count($ids)) {
                throw new FieldError('form', 'fees.setup.not_found');
            }

            $yearly = MoveToYearlyPlan::open($plan);
            if ($yearly) {
                MoveToYearlyPlan::lockFirst($enrolments);
            }
            $feeEnrolmentIds = $enrolments->map(fn (Enrolment $enrolment): string => $this->ensureFor($enrolment))->values()->all();
            $locked = $yearly
                ? FeeEnrolmentLocks::feeEnrolmentsOf(array_values(array_unique($enrolments->map(fn (Enrolment $enrolment): string => $enrolment->student_id)->all())))->whereIn('id', $feeEnrolmentIds)->values()
                : FeeEnrolment::query()->whereIn('id', $feeEnrolmentIds)->orderBy('id')->lockForUpdate()->get();
            // R41: the first student (in student id order) whose year's calendar has no rows of the plan.
            $billable = CalendarPlans::yearsWith($plan, array_values(array_unique($enrolments->map(fn (Enrolment $enrolment): string => $enrolment->academic_year_id)->values()->all())));
            $unbillable = $enrolments->first(fn (Enrolment $enrolment): bool => ! in_array($enrolment->academic_year_id, $billable, true));
            if ($unbillable !== null) {
                throw new FieldError('plan', 'fees.setup.plan_not_in_calendar_for', [...CalendarPlans::replace($unbillable->academic_year_id, $plan), 'name' => $unbillable->student->fullName()]);
            }
            $covers = SetFeePlan::planCovers(array_values($locked->map(fn (FeeEnrolment $row): string => $row->enrolment_id)->all()));
            foreach ($locked as $row) {
                try {
                    $moved = $enrolments->get($row->enrolment_id);
                    if ($yearly && $moved !== null && SetFeePlan::charged($row, $fromMonth, $covers[$row->enrolment_id] ?? [])) {
                        $this->yearly->handle($moved, $row, $fromMonth, $userId);

                        continue;
                    }
                    SetFeePlan::applyLocked($row, $plan, $fromMonth, $userId, $covers[$row->enrolment_id] ?? []);
                } catch (FieldError $e) {
                    $student = $enrolments->get($row->enrolment_id)->student ?? throw $e;
                    $name = ['name' => $student->fullName()];
                    throw match ($e->messageKey) {
                        'fees.enrolment.month_after_period' => new FieldError('from_month', 'fees.setup.month_after_period_for', $name),
                        'fees.enrolment.month_charged' => new FieldError('from_month', 'fees.setup.month_charged_for', $name),
                        'fees.enrolment.yearly_needs_unpaid' => new FieldError('from_month', 'fees.setup.yearly_needs_unpaid_for', $name),
                        'fees.enrolment.yearly_not_charged' => new FieldError('from_month', 'fees.setup.yearly_not_charged_for', $name),
                        default => $e,
                    };
                }
            }
        });
    }

    /**
     * $enrolment's fee enrolment, made where it has none; a default plan missing from its year's calendar is refused
     * naming the student (`plan`, `fees.setup.default_plan_not_in_calendar_for`; ledger m32).
     */
    private function ensureFor(Enrolment $enrolment): string
    {
        try {
            return $this->ensure->handle($enrolment)->id;
        } catch (FieldError $refused) {
            throw EnsureFeeEnrolment::refusedAs($refused, [
                'fees.enrolment.plan_not_in_calendar' => new FieldError('plan', 'fees.setup.default_plan_not_in_calendar_for', [...$refused->replace, 'name' => $enrolment->student->fullName()]),
            ], 'plan');
        }
    }
}

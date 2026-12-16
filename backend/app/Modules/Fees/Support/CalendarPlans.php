<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;
use Illuminate\Support\Str;

/**
 * Which plans an academic year's fee calendar can bill (pilot plan F1.2, R41): a plan with no row in the year would
 * bill a student on it nothing, and nothing would say so (a year whose calendar was made before quarterly existed).
 * SetFeePlan, SetPlanForMany and EnsureFeeEnrolment refuse such a plan; AddPlanToCalendar adds its rows. Rows are
 * only ever added to a year (no Action deletes one), so a plan found here stays billable: no lock is needed.
 */
final class CalendarPlans
{
    /**
     * The ids among $yearIds whose calendar has a row of $plan.
     *
     * @param  list<string>  $yearIds
     * @return list<string>
     */
    public static function yearsWith(FeePlan $plan, array $yearIds): array
    {
        return array_values(array_unique(FeePlanInstalment::query()->whereIn('academic_year_id', $yearIds)->where('plan', $plan)
            ->get(['academic_year_id'])->map(fn (FeePlanInstalment $row): string => $row->academic_year_id)->all()));
    }

    /** Whether $yearId's calendar has a row of $plan. */
    public static function has(string $yearId, FeePlan $plan): bool
    {
        return self::yearsWith($plan, [$yearId]) !== [];
    }

    /** The plan as the refusals and the Calendar screen name it in a sentence ("quarterly"). */
    public static function name(FeePlan $plan): string
    {
        return Str::lower(__('fees.plan.'.$plan->value));
    }

    /**
     * The placeholders of a refusal of $plan having no row in $yearId: `:year` (its name) and `:plan` (name()).
     *
     * @return array{year: string, plan: string}
     */
    public static function replace(string $yearId, FeePlan $plan): array
    {
        return ['year' => AcademicYear::query()->findOrFail($yearId)->name, 'plan' => self::name($plan)];
    }
}

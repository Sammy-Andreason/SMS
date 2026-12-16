<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Contracts\SettingGuard;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;

/**
 * Fees' guard of its default plan (F1.2 review F1), called by SaveSetting under the settings lock: `fees.default_plan`
 * is refused (`fees.setup.default_plan_not_in_calendar`, naming the year) while the fee calendar of a school year
 * not yet ended (ends on or after today) has rows but none of that plan, a year whose calendar was made before the
 * quarterly plan existed. Saved anyway, EnsureFeeEnrolment would refuse every student with no fee enrolment yet, and
 * with it every payment, deposit, opening balance, charge and concession for them; it stays as the backstop. A year
 * with no calendar is CreateFeeCalendar's to make, with every plan; an ended year enrols nobody new.
 *
 * Plain reads, no lock: rows are never taken from a year whose calendar is in use, and a recreate writes every plan,
 * so a plan found stays found. Taking no year lock keeps the order "settings, then year" that CreateFeeCalendar and
 * RecreateFeeCalendar hold, and AddPlanToCalendar takes the year only.
 */
final readonly class DefaultPlanGuard implements SettingGuard
{
    public const string KEY = 'fees.default_plan';

    public function __construct(private SchoolClock $clock) {}

    public function check(array $values, Settings $settings): void
    {
        $plan = is_string($values[self::KEY] ?? null) ? FeePlan::tryFrom($values[self::KEY]) : null;
        if ($plan === null) {
            return;
        }

        // Not ended, in order; of those, the ones with a calendar; of those, the first with no row of $plan.
        $running = array_values(AcademicYear::query()->where('ends_on', '>=', $this->clock->today()->toDateString())->orderBy('starts_on')->get()
            ->map(fn (AcademicYear $year): string => $year->id)->all());
        $withCalendar = array_values(array_unique(FeePlanInstalment::query()->whereIn('academic_year_id', $running)->get(['academic_year_id'])
            ->map(fn (FeePlanInstalment $row): string => $row->academic_year_id)->all()));
        $billable = CalendarPlans::yearsWith($plan, $withCalendar);
        foreach ($running as $yearId) {
            if (in_array($yearId, $withCalendar, true) && ! in_array($yearId, $billable, true)) {
                throw new FieldError(self::KEY, 'fees.setup.default_plan_not_in_calendar', CalendarPlans::replace($yearId, $plan));
            }
        }
    }
}

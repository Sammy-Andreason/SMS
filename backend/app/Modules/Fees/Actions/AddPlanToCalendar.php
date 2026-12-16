<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\DefaultCalendar;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Adds $plan's rows to a year's fee calendar that has none of them (pilot plan F1.2; spec 5, "a year already in use"):
 * a calendar made before quarterly existed keeps its fifteen rows and, once a charge uses one, can no longer be
 * recreated. The rows are the default calendar's for that plan (DefaultCalendar::rows), with the school's stored
 * `fees.calendar.last_issue_month` (read, never saved). It works whether or not other rows of the year are used: it
 * moves none of them. Their dates can then be moved one by one (SaveInstalment) until a charge uses them.
 *
 * It adds no schedule term (plan note N8, R25): a published version cannot gain one, and a plan with no term has a
 * rate of nothing; the next draft carries a term for every plan.
 *
 * Refused when the year has no calendar (`form`, `fees.calendar.missing`: CreateFeeCalendar makes it) and when the
 * plan already has rows there (`form`, `fees.calendar.plan_exists`). The year's row is held FOR UPDATE while it looks,
 * as CreateFeeCalendar holds it, so two adds at once write one set (the second waits, then finds the first's rows;
 * the unique index on plan and seq is the backstop). Needs fees.setup.manage. Auditable writes each row's
 * `fees.instalment.created`.
 */
final readonly class AddPlanToCalendar
{
    public function __construct(private CurrentSchool $current, private Settings $settings) {}

    public function handle(AcademicYear $year, FeePlan $plan): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        Transactions::run(function () use ($year, $plan): void {
            $locked = AcademicYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();

            $plans = FeePlanInstalment::query()->where('academic_year_id', $locked->id)->distinct()->pluck('plan')->all();
            if ($plans === []) {
                throw new FieldError('form', 'fees.calendar.missing');
            }
            if (in_array($plan, $plans, true)) {
                throw new FieldError('form', 'fees.calendar.plan_exists');
            }

            $lastIssueMonth = $this->settings->fresh(DefaultCalendar::LAST_ISSUE_MONTH)->intOrNull(DefaultCalendar::LAST_ISSUE_MONTH);
            foreach (DefaultCalendar::rows($locked, $lastIssueMonth, $plan) as $row) {
                (new FeePlanInstalment(['academic_year_id' => $locked->id]))->fill(DefaultCalendar::attributes($row))->save();
            }
        });
    }
}

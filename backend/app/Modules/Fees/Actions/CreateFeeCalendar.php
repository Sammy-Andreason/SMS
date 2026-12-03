<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\WritesFeeCalendar;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Writes $year's fee calendar, once (design 3.3; D3, D4, ruling R4): for each plan the template's instalments over
 * the year's twelve fee months, from the month its `starts_on` is in (the pilot's March to February): monthly 12 rows
 * of one month, half-yearly two of six, annual one of twelve, each issued on the 1st of its first month and due on
 * the 10th. With $lastIssueMonth (a calendar month), the instalments whose first month comes after that month
 * are issued and due in it instead (DefaultCalendar); it is saved as `fees.calendar.last_issue_month` in the same
 * transaction, first, so the settings lock comes before the year's row (review M1; refused outside 1 to 12 as `fees.calendar.last_issue_month` / `settings.invalid`). The setting is
 * the school's, one value for every year: it says how the calendar made last was made, and a year made earlier keeps
 * its rows as they were written.
 *
 * Refused when the year has a calendar already (`form`, `fees.calendar.exists`): the year's row is held FOR UPDATE
 * while it is looked for, so two creates at once write one calendar (the second waits, then finds the first's rows;
 * the unique index is the backstop). Needs fees.setup.manage. Auditable writes each row's `fees.instalment.created`.
 */
final readonly class CreateFeeCalendar
{
    use WritesFeeCalendar;

    public function __construct(private CurrentSchool $current, private Settings $settings, private SaveSetting $saveSetting) {}

    /** @param  int|null  $lastIssueMonth  `fees.calendar.last_issue_month` to save with it (null: each in its own month) */
    public function handle(AcademicYear $year, ?int $lastIssueMonth): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        Transactions::run(function () use ($year, $lastIssueMonth): void {
            $this->saveLastIssueMonth($lastIssueMonth);
            $locked = AcademicYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();

            if (FeePlanInstalment::query()->where('academic_year_id', $locked->id)->exists()) {
                throw new FieldError('form', 'fees.calendar.exists');
            }

            $this->writeCalendar($locked, $lastIssueMonth, []);
        });
    }
}

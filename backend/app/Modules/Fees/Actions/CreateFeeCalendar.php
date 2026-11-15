<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\DefaultCalendar;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Writes $year's fee calendar, once (design 3.3; D3, D4, ruling R4): for each plan the template's instalments over
 * the year's twelve fee months, from the month its `starts_on` is in (the pilot's March to February): monthly 12 rows
 * of one month, half-yearly two of six, annual one of twelve, each issued on the 1st of its first month and due on
 * the 10th. With $lastIssueMonth (a calendar month), the instalments whose first month comes after that month
 * are issued and due in it instead (DefaultCalendar); it is saved as `fees.calendar.last_issue_month` in the same
 * transaction (SaveSetting, when it differs from the stored value; refused outside 1 to 12 as
 * `fees.calendar.last_issue_month` / `settings.invalid`), so the setting always says how the calendar was made.
 *
 * Refused when the year has a calendar already (`form`, `fees.calendar.exists`): the year's row is held FOR UPDATE
 * while it is looked for, so two creates at once write one calendar, and the unique index is the backstop. Needs
 * fees.setup.manage. Auditable writes each row's `fees.instalment.created`.
 */
final readonly class CreateFeeCalendar
{
    public function __construct(private CurrentSchool $current, private Settings $settings, private SaveSetting $saveSetting) {}

    /** @param  int|null  $lastIssueMonth  `fees.calendar.last_issue_month` to save with it (null: each in its own month) */
    public function handle(AcademicYear $year, ?int $lastIssueMonth): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        try {
            Transactions::run(function () use ($year, $lastIssueMonth): void {
                $locked = AcademicYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();

                if (FeePlanInstalment::query()->where('academic_year_id', $locked->id)->exists()) {
                    throw new FieldError('form', 'fees.calendar.exists');
                }

                if ($lastIssueMonth !== $this->settings->intOrNull(DefaultCalendar::LAST_ISSUE_MONTH)) {
                    $this->saveSetting->handle(DefaultCalendar::LAST_ISSUE_MONTH, $lastIssueMonth);
                }

                foreach (DefaultCalendar::rows($locked, $lastIssueMonth) as $row) {
                    FeePlanInstalment::query()->create(['academic_year_id' => $locked->id, ...DefaultCalendar::attributes($row)]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('form', 'fees.calendar.exists');
        }
    }
}

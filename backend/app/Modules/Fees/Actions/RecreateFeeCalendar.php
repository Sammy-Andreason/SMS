<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\WritesFeeCalendar;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\CalendarUse;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Writes $year's fee calendar again (design 3.3; D3, ruling R4), from the template and $lastIssueMonth, saved as
 * `fees.calendar.last_issue_month` in the same transaction as CreateFeeCalendar saves it: how a calendar made before
 * D3 was settled, or with dates moved by hand, is put right. The rows are always the same ones, keyed by plan and
 * seq, so each is updated in place and nothing is deleted; Auditable writes each change as `fees.instalment.updated`
 * (a row already right writes nothing). The setting is the school's, one value for every year, so saving it here
 * changes no other year's rows.
 *
 * Refused when the year has no calendar yet (`form`, `fees.calendar.missing`: CreateFeeCalendar makes it) and once
 * any charge points at a row of the year (`form`, `fees.calendar.used`; CalendarUse, from C5b). The year's row and
 * its calendar rows are held FOR UPDATE, after the setting is saved (the settings lock first, review M1). Needs
 * fees.setup.manage.
 */
final readonly class RecreateFeeCalendar
{
    use WritesFeeCalendar;

    public function __construct(private CurrentSchool $current, private Settings $settings, private SaveSetting $saveSetting, private CalendarUse $use) {}

    /** @param  int|null  $lastIssueMonth  `fees.calendar.last_issue_month` to save with it (null: each in its own month) */
    public function handle(AcademicYear $year, ?int $lastIssueMonth): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        Transactions::run(function () use ($year, $lastIssueMonth): void {
            $this->saveLastIssueMonth($lastIssueMonth);
            $locked = AcademicYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();

            $existing = [];
            foreach (FeePlanInstalment::query()->where('academic_year_id', $locked->id)->lockForUpdate()->get() as $row) {
                $existing[$row->plan->value][$row->seq] = $row;
            }
            if ($existing === []) {
                throw new FieldError('form', 'fees.calendar.missing');
            }
            if ($this->use->usedRowIds($locked) !== []) {
                throw new FieldError('form', 'fees.calendar.used');
            }

            $this->writeCalendar($locked, $lastIssueMonth, $existing);
        });
    }
}

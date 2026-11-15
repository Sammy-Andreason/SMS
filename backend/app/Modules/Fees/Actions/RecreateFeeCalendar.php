<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\CalendarUse;
use App\Modules\Fees\Support\DefaultCalendar;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Writes $year's fee calendar again, from the template and $lastIssueMonth, saved as `fees.calendar.last_issue_month`
 * in the same transaction as CreateFeeCalendar saves it (design
 * 3.3; D3, ruling R4): how a calendar made before D3 was settled, or with dates moved by hand, is put right. The rows
 * are always the same ones, keyed by plan and seq, so each is updated in place and nothing is deleted; Auditable
 * writes each change as `fees.instalment.updated` (a row already right writes nothing).
 *
 * Refused when the year has no calendar yet (`form`, `fees.calendar.missing`: CreateFeeCalendar makes it) and once
 * any charge points at a row of the year (`form`, `fees.calendar.used`; CalendarUse, from C5b). The year's row is
 * held FOR UPDATE, as CreateFeeCalendar holds it. The rows of a plan never overlap, so when the year's start moved
 * they are updated in the direction they move (the last first when later), never through an overlap. Needs
 * fees.setup.manage.
 */
final readonly class RecreateFeeCalendar
{
    public function __construct(private CurrentSchool $current, private Settings $settings, private SaveSetting $saveSetting, private CalendarUse $use) {}

    /** @param  int|null  $lastIssueMonth  `fees.calendar.last_issue_month` to save with it (null: each in its own month) */
    public function handle(AcademicYear $year, ?int $lastIssueMonth): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        Transactions::run(function () use ($year, $lastIssueMonth): void {
            $locked = AcademicYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();

            $existing = [];
            foreach (FeePlanInstalment::query()->where('academic_year_id', $locked->id)->lockForUpdate()->get() as $row) {
                $existing[$row->plan->value][$row->seq] = $row;
            }
            if ($existing === []) {
                throw new FieldError('form', 'fees.calendar.missing');
            }
            if ($this->use->yearIsUsed($locked)) {
                throw new FieldError('form', 'fees.calendar.used');
            }

            if ($lastIssueMonth !== $this->settings->intOrNull(DefaultCalendar::LAST_ISSUE_MONTH)) {
                $this->saveSetting->handle(DefaultCalendar::LAST_ISSUE_MONTH, $lastIssueMonth);
            }

            $wanted = [];
            foreach (DefaultCalendar::rows($locked, $lastIssueMonth) as $row) {
                $wanted[$row['plan']->value][] = DefaultCalendar::attributes($row);
            }

            foreach ($wanted as $plan => $rows) {
                $first = $existing[$plan][1] ?? null;
                if ($first !== null && $first->covers_from->toDateString() < $rows[0]['covers_from']) {
                    $rows = array_reverse($rows);
                }
                foreach ($rows as $attributes) {
                    $row = $existing[$plan][$attributes['seq']] ?? new FeePlanInstalment(['academic_year_id' => $locked->id]);
                    $row->fill($attributes)->save();
                }
            }
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\DefaultCalendar;
use App\Modules\School\Models\AcademicYear;

/**
 * The one writer of a year's default fee calendar, shared by CreateFeeCalendar and RecreateFeeCalendar, which hold
 * the year's row FOR UPDATE and make their own refusals first. Uses the Action's own `$settings` (Settings) and `$saveSetting` (SaveSetting).
 */
trait WritesFeeCalendar
{
    /**
     * Saves $lastIssueMonth as `fees.calendar.last_issue_month` when it differs from the stored value (SaveSetting
     * refuses one outside 1 to 12), then writes DefaultCalendar's rows: each existing row (by plan and seq) updated
     * in place, a missing one created. The rows of a plan never overlap, so when they move later (the year's start
     * changed) the last is written first, never through an overlap.
     *
     * @param  array<string, array<int, FeePlanInstalment>>  $existing  plan value => seq => row, held FOR UPDATE
     */
    private function writeCalendar(AcademicYear $locked, ?int $lastIssueMonth, array $existing): void
    {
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
    }
}

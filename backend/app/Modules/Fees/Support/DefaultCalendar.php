<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\FeePlan;
use App\Modules\School\Models\AcademicYear;
use Carbon\CarbonImmutable;

/**
 * The default fee calendar of an academic year (design 3.3; D3, D4, ruling R4), worked out and not stored: for each
 * plan, the template's instalments over the year's twelve fee months (FeeYear), each covering whole months, issued
 * on the template's issue day of its first month and due on its due day (the 1st and the 10th). With a last issue
 * month (`fees.calendar.last_issue_month`, a calendar month 1 to 12), every instalment whose first month comes after
 * that month in the fee year is issued and due in that month instead: 12, for a March year, bills the January and
 * February instalments with December's. Null moves nothing. Any calendar month is understood here, as a place in
 * the fee year; the calendar screen offers only R4's choice, the month holding the year's last day (ruling I1), but
 * the meaning stays general. CreateFeeCalendar and RecreateFeeCalendar write it; the calendar screen previews it.
 */
final class DefaultCalendar
{
    /** D3: the calendar month the fee year's later instalments are billed in; null bills each in its own month. */
    public const string LAST_ISSUE_MONTH = 'fees.calendar.last_issue_month';

    /**
     * The fifteen rows (12 monthly, 2 half-yearly, 1 annual with the standard template), by plan then seq.
     *
     * @return list<array{plan: FeePlan, seq: int, covers_from: CarbonImmutable, covers_to: CarbonImmutable, issue_on: CarbonImmutable, due_on: CarbonImmutable}>
     */
    public static function rows(AcademicYear $year, ?int $lastIssueMonth): array
    {
        $calendar = FeesTemplate::rows()['calendar'];
        $months = FeeYear::months($year);
        $last = self::lastIssueFeeMonth($year, $lastIssueMonth);

        $rows = [];
        foreach (FeePlan::cases() as $plan) {
            [$count, $each] = $calendar['plans'][$plan->value];
            for ($seq = 1; $seq <= $count; $seq++) {
                $from = $months[($seq - 1) * $each];
                $billedIn = $last !== null && $from->greaterThan($last) ? $last : $from;
                $rows[] = [
                    'plan' => $plan,
                    'seq' => $seq,
                    'covers_from' => $from,
                    'covers_to' => $months[$seq * $each - 1]->endOfMonth()->startOfDay(),
                    'issue_on' => $billedIn->setDay($calendar['issue_day']),
                    'due_on' => $billedIn->setDay($calendar['due_day']),
                ];
            }
        }

        return $rows;
    }

    /**
     * A row of rows() as the model's attributes (its plan and seq, and its dates as Y-m-d).
     *
     * @param  array{plan: FeePlan, seq: int, covers_from: CarbonImmutable, covers_to: CarbonImmutable, issue_on: CarbonImmutable, due_on: CarbonImmutable}  $row
     * @return array{plan: FeePlan, seq: int, covers_from: string, covers_to: string, issue_on: string, due_on: string}
     */
    public static function attributes(array $row): array
    {
        return [
            'plan' => $row['plan'],
            'seq' => $row['seq'],
            'covers_from' => $row['covers_from']->toDateString(),
            'covers_to' => $row['covers_to']->toDateString(),
            'issue_on' => $row['issue_on']->toDateString(),
            'due_on' => $row['due_on']->toDateString(),
        ];
    }

    /** The fee month (its first) that calendar month $month is in the year's fee year, or null for none. */
    public static function lastIssueFeeMonth(AcademicYear $year, ?int $month): ?CarbonImmutable
    {
        if ($month === null) {
            return null;
        }

        $first = FeeYear::firstMonth($year);

        return $first->addMonths(($month - $first->month + FeeYear::MONTHS) % FeeYear::MONTHS);
    }

    /**
     * The fee months that start after the academic year's last day (the pilot's January and February): the
     * instalments a school may choose to bill with an earlier month.
     *
     * @return list<CarbonImmutable>
     */
    public static function monthsAfterYearEnds(AcademicYear $year): array
    {
        $ends = CarbonImmutable::parse($year->ends_on->toDateString());

        return array_values(array_filter(FeeYear::months($year), fn (CarbonImmutable $month): bool => $month->greaterThan($ends)));
    }
}

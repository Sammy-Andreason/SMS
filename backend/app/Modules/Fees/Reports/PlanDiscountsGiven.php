<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Queries\GivenPlanDiscounts;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;

/**
 * Plan discounts given (pilot plan F2.4; spec 6.1; R48): a discount for paying in time is given on the received-on
 * date the clerk typed, with nobody approving it, so this is the check after the fact. A row per plan discount in
 * force given in the range (`from`, `to`; the discount's own day): the student, the class, the charge, the discount,
 * the offer's last day, and the payment that completed it (GivenPlanDiscounts, R191): its receipt, its received-on
 * day, the day it was entered (`recorded_at`, the school's day) and who entered it. A row whose payment was entered
 * after the last day is flagged "Entered late". A discount taken back is listed again on the day it was taken back,
 * below nothing and flagged "Taken back", so each month's total is that month's P23 net of reversals (final review
 * B, M1); the discount's own row still names the payment that earned it, its receipt marked voided when that payment
 * is void (pilot browser test, Major 5). With `flagged` = `late` only those rows are listed. Then the total of the rows
 * listed (pilot browser test, Major 6), and with every row listed the total of those flagged too. A range with no
 * discount has no rows at all, so the screen says it is empty (Minor 11).
 */
final class PlanDiscountsGiven extends FeeReport
{
    public const string KEY = FeeReports::PLAN_DISCOUNTS_GIVEN;

    /** Every discount given. */
    public const string ALL = 'all';

    /** Only those whose payment was entered after the offer's last day. */
    public const string LATE = 'late';

    public function period(array $params): string
    {
        return FeeReports::rangeText(...FeeReports::range($params));
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.column.student'),
            Column::make('class', 'fees.reports.column.class'),
            Column::make('charge', 'fees.reports.plan_discounts_given.charge'),
            Column::make('amount', 'fees.reports.plan_discounts_given.amount'),
            Column::make('by', 'fees.reports.plan_discounts_given.by'),
            Column::make('receipt', 'fees.reports.plan_discounts_given.receipt'),
            Column::make('received_on', 'fees.reports.plan_discounts_given.received_on'),
            Column::make('entered_on', 'fees.reports.plan_discounts_given.entered_on'),
            Column::make('entered_by', 'fees.reports.plan_discounts_given.entered_by'),
            Column::make('flag', 'fees.reports.plan_discounts_given.flag'),
        ];
    }

    public function rows(array $params): iterable
    {
        $onlyLate = self::flagged($params) === self::LATE;
        $clock = app(SchoolClock::class);
        $total = Money::zero();
        $lateTotal = Money::zero();
        $listed = 0;
        foreach (GivenPlanDiscounts::between(...FeeReports::range($params)) as $given) {
            $enteredOn = $given['recordedAt'] === null ? null : $clock->local($given['recordedAt'])->startOfDay();
            // A discount taken back since no longer stands: never counted late, so the late total is what stands
            // (browser fix review m3).
            $late = ! $given['takenBack'] && ! $given['reversed'] && $enteredOn !== null && $enteredOn->toDateString() > $given['by']->toDateString();
            $lateTotal = $late ? $lateTotal->plus($given['amount']) : $lateTotal;
            if ($onlyLate && ! $late) {
                continue;
            }
            $total = $total->plus($given['amount']);
            $listed++;
            yield [
                'name' => $given['name'],
                'class' => $given['class'],
                'charge' => $given['charge'],
                'amount' => $given['amount'],
                'by' => FeeReports::dayText($given['by']),
                'receipt' => $given['receipt'] !== null && $given['voided'] ? (string) __('fees.reports.plan_discounts_given.receipt_voided', ['receipt' => $given['receipt']]) : $given['receipt'],
                'received_on' => $given['receivedOn'] === null ? null : FeeReports::dayText($given['receivedOn']),
                'entered_on' => $enteredOn === null ? null : FeeReports::dayText($enteredOn),
                'entered_by' => $given['enteredBy'],
                'flag' => match (true) {
                    $given['takenBack'] => (string) __('fees.reports.plan_discounts_given.taken_back'),
                    $late => (string) __('fees.reports.plan_discounts_given.entered_late'),
                    default => '',
                },
            ];
        }
        if ($listed === 0) {
            return;
        }
        yield ['name' => (string) __('fees.reports.total'), 'amount' => $total];
        if (! $onlyLate) {
            yield ['name' => (string) __('fees.reports.plan_discounts_given.late_total'), 'amount' => $lateTotal];
        }
    }

    /**
     * $params' `flagged` when it is `all` or `late`, else `all`.
     *
     * @param  array<string, mixed>  $params
     */
    public static function flagged(array $params): string
    {
        $flagged = $params['flagged'] ?? null;

        return $flagged === self::LATE ? self::LATE : self::ALL;
    }
}

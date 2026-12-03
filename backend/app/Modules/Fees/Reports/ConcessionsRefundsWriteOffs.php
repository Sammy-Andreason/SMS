<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\AdjustmentEvents;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * Concessions, cancellations, write-offs and refunds over a range (`from`, `to`; design 8.1 "for the principal and the
 * auditor"; C14): every event in day order (AdjustmentEvents: an adjustment on its journal's day, a refund asked for,
 * approved or rejected, paid on its paid day and voided on its reversal's day; carries 1 and 2), the total of each
 * kind, then the two advance figures as of the last day (C12): what the books hold on Fees received in advance (less
 * the refunds paid by then) and what is free to use (less the refunds asked for and still waiting then).
 */
final class ConcessionsRefundsWriteOffs extends FeeReport
{
    public const string KEY = FeeReports::ADJUSTMENTS;

    public function period(array $params): string
    {
        return FeeReports::rangeText(...FeeReports::range($params));
    }

    public function columns(): array
    {
        return [
            Column::make('day', 'fees.reports.column.day'),
            Column::make('kind', 'fees.reports.column.kind'),
            Column::make('name', 'fees.reports.column.student'),
            Column::make('reference', 'fees.reports.column.reference'),
            Column::make('amount', 'fees.reports.column.amount'),
            Column::make('reason', 'fees.reports.column.reason'),
        ];
    }

    public function rows(array $params): iterable
    {
        [$from, $to] = FeeReports::range($params);
        $totals = [];
        foreach (AdjustmentEvents::between($from, $to) as $event) {
            $kind = (string) __('fees.reports.adjustments.'.$event['kind']);
            yield ['day' => FeeReports::dayText($event['day']), 'kind' => $kind, 'name' => $event['student'], 'reference' => $event['reference'], 'amount' => $event['amount'], 'reason' => $event['reason']];
            $totals[$kind] = ($totals[$kind] ?? Money::zero())->plus($event['amount']);
        }
        foreach ($totals as $kind => $amount) {
            yield ['kind' => $kind, 'name' => (string) __('fees.reports.total'), 'amount' => $amount];
        }

        $books = Money::sum(app(PartyBalances::class)->balances(PaymentRecorded::ADVANCE, PartyKind::Student, $to));
        yield ['name' => (string) __('fees.reports.advance_books'), 'amount' => $books];
        yield ['name' => (string) __('fees.reports.advance_usable'), 'amount' => $books->minusAllowingNegative(AdjustmentEvents::heldBy($to))];
    }
}

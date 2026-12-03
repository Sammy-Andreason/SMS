<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\Models\FeeConcession;
use App\Platform\Ui\Table\Column;

/**
 * A concession as the screens name it (type, head and type loaded): "Scholarship, 25% of Tuition" or "Staff child,
 * Nu. 2,000.00 a month of Tuition"; its months, "From April 2026", "April 2026 to June 2026" or, ended before its
 * first month, "Ended before it started"; and the columns the concession lists share.
 */
final class ConcessionLabel
{
    public static function of(FeeConcession $concession): string
    {
        return (string) __('fees.concessions.label', ['type' => $concession->type->name, 'terms' => self::terms($concession), 'head' => $concession->head->name]);
    }

    public static function terms(FeeConcession $concession): string
    {
        return $concession->method === ConcessionMethod::Percent
            ? (string) __('fees.concessions.percent', ['percent' => DiscountRate::toPercent($concession->rate ?? '0')])
            : (string) __('fees.concessions.per_month', ['amount' => $concession->amount?->format() ?? '']);
    }

    public static function months(FeeConcession $concession): string
    {
        return match (true) {
            $concession->to_month === null => (string) __('fees.concessions.from', ['month' => MonthLabels::month($concession->from_month)]),
            $concession->to_month->lessThan($concession->from_month) => (string) __('fees.concessions.never_applied'),
            default => MonthLabels::range($concession->from_month, $concession->to_month->endOfMonth()),
        };
    }

    /**
     * The columns every concession list shows (the concessions list, the approvals screen; their student, type and
     * head loaded): the student, the concession, its months (sortable) and its reason.
     *
     * @return list<Column>
     */
    public static function columns(): array
    {
        return [
            Column::make('student', 'fees.concessions.student')
                ->format(fn (FeeConcession $row): string => $row->feeEnrolment->enrolment->student->fullName()),
            Column::make('concession', 'fees.concessions.what')->format(fn (FeeConcession $row): string => self::of($row)),
            Column::make('from_month', 'fees.concessions.months')->sortable()->format(fn (FeeConcession $row): string => self::months($row)),
            Column::make('reason', 'fees.concessions.reason'),
        ];
    }
}

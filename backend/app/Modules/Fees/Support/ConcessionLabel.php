<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\Models\FeeConcession;

/**
 * A concession as the screens name it (type, head and type loaded): "Scholarship, 25% of Tuition" or "Staff child,
 * Nu. 2,000.00 a month of Tuition"; and its months, "From April 2026" or "April 2026 to June 2026".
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
        return $concession->to_month === null
            ? (string) __('fees.concessions.from', ['month' => MonthLabels::month($concession->from_month)])
            : MonthLabels::range($concession->from_month, $concession->to_month->endOfMonth());
    }
}

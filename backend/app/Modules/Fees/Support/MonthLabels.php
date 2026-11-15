<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use Carbon\CarbonInterface;

/** How the fee screens name months: "March 2026", "March 2026 to August 2026", and a month picker's options. */
final class MonthLabels
{
    public static function month(CarbonInterface $month): string
    {
        return $month->translatedFormat('F Y');
    }

    /** One month by its name; several as "from to to". */
    public static function range(CarbonInterface $from, CarbonInterface $to): string
    {
        return $from->format('Y-m') === $to->format('Y-m')
            ? self::month($from)
            : (string) __('fees.months_range', ['from' => self::month($from), 'to' => self::month($to)]);
    }

    /**
     * @param  list<CarbonInterface>  $months
     * @return array<string, string> `Y-m-d` => "November 2026"
     */
    public static function options(array $months): array
    {
        $options = [];
        foreach ($months as $month) {
            $options[$month->toDateString()] = self::month($month);
        }

        return $options;
    }
}

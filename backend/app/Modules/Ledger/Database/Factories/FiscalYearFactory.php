<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\FiscalYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A bare calendar year, with no periods. Each one made is the year after the last, from 3000, far from any year a
 * test writes on purpose, so two never overlap; but a year 3000 sits after the school's real years, so
 * CreateFiscalYear's follow-on rule then refuses the next real one. A test that needs a usable year, its months
 * and the follow-on rule (posting, closing) makes it with CreateFiscalYear instead.
 *
 * @extends Factory<FiscalYear>
 */
class FiscalYearFactory extends Factory
{
    protected $model = FiscalYear::class;

    private static int $nextYear = 3000;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return self::calendarYear(self::takeYear());
    }

    /** The next unused factory year: a FiscalPeriodFactory takes one for its own year. */
    public static function takeYear(): int
    {
        return self::$nextYear++;
    }

    /**
     * @return array{name: string, starts_on: string, ends_on: string}
     */
    public static function calendarYear(int $year): array
    {
        return ['name' => (string) $year, 'starts_on' => "{$year}-01-01", 'ends_on' => "{$year}-12-31"];
    }
}

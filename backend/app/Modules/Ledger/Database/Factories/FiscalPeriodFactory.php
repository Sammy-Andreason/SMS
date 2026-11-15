<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\PeriodStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * January of a new factory year, open; forYear() gives a month of a year already made.
 *
 * @extends Factory<FiscalPeriod>
 */
class FiscalPeriodFactory extends Factory
{
    protected $model = FiscalPeriod::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $year = FiscalYearFactory::takeYear();

        return [
            'fiscal_year_id' => FiscalYear::factory()->state(FiscalYearFactory::calendarYear($year)),
            'starts_on' => "{$year}-01-01",
            'ends_on' => "{$year}-01-31",
            'status' => PeriodStatus::Open,
        ];
    }

    /** Month $month (0 for the first) of $year. */
    public function forYear(FiscalYear $year, int $month = 0): static
    {
        $first = $year->starts_on->addMonths($month);

        return $this->state(['fiscal_year_id' => $year->id, 'starts_on' => $first->toDateString(), 'ends_on' => $first->endOfMonth()->toDateString()]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\PeriodStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The first month of a new factory year, open.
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
        return [
            'fiscal_year_id' => FiscalYear::factory(),
            'starts_on' => fn (array $attributes): string => self::yearStart($attributes)->toDateString(),
            'ends_on' => fn (array $attributes): string => self::yearStart($attributes)->endOfMonth()->toDateString(),
            'status' => PeriodStatus::Open,
        ];
    }

    /** @param  array<array-key, mixed>  $attributes */
    private static function yearStart(array $attributes): CarbonImmutable
    {
        $id = $attributes['fiscal_year_id'] ?? null;

        return FiscalYear::query()->whereKey(is_string($id) ? $id : '')->firstOrFail()->starts_on;
    }
}

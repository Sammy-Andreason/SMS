<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\FiscalYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A calendar year with no periods, far from any year a test writes on purpose: each one made is the year after the
 * last, so two in one school never overlap. (CreateFiscalYear makes a year with its months.)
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
        $year = self::$nextYear++;

        return ['name' => (string) $year, 'starts_on' => "{$year}-01-01", 'ends_on' => "{$year}-12-31"];
    }
}

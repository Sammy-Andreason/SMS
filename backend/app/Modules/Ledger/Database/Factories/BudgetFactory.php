<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft budget of Nu. 1,000 for a new financial year, with no lines (tests only).
 *
 * @extends Factory<Budget>
 */
class BudgetFactory extends Factory
{
    protected $model = Budget::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fiscal_year_id' => FiscalYear::factory(),
            'name' => 'A budget',
            'total_amount' => Money::ngultrum(1_000),
            'status' => BudgetStatus::Draft,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft budget of Nu. 1,000 for a new financial year, with one yearly line of its total on a new expense account, so
 * its lines add up to it at commit (budget_lines_sum; tests only). BudgetLineFactory's own budget is made without it
 * (withoutAfterCreating()), so that line alone adds up.
 *
 * @extends Factory<Budget>
 */
class BudgetFactory extends Factory
{
    protected $model = Budget::class;

    public function configure(): static
    {
        return $this->afterCreating(function (Budget $budget): void {
            BudgetLine::factory()->create(['budget_id' => $budget->id, 'amount' => $budget->total_amount]);
        });
    }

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

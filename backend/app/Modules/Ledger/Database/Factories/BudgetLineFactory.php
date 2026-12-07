<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A yearly line of Nu. 1,000 on a new expense account, of a new draft budget (tests only).
 *
 * @extends Factory<BudgetLine>
 */
class BudgetLineFactory extends Factory
{
    protected $model = BudgetLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'budget_id' => Budget::factory(),
            'account_id' => LedgerAccount::factory(),
            'fiscal_period_id' => null,
            'amount' => Money::ngultrum(1_000),
            'is_deduction' => false,
        ];
    }
}

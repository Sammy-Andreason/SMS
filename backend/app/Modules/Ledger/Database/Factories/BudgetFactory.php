<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use WeakMap;

/**
 * A draft budget of Nu. 1,000 for a new financial year, with one yearly line of its total on a new expense account, so
 * its lines add up to it at commit (budget_lines_sum; tests only). BudgetLineFactory's own budget is made without it
 * (withoutAfterCreating()), so that line alone adds up.
 *
 * A budget asked for in another status (wave A re-review m2) is made as the Actions make it: inserted as a draft, given
 * its line while it still takes lines (budget_lines_draft refuses a line on any other status), then moved to the status
 * and decision fields it was asked for (the caller gives those the status needs, such as the submitter). Only create()
 * moves it on: make(), or create() with withoutAfterCreating(), gives such a budget back as a draft.
 *
 * @extends Factory<Budget>
 */
class BudgetFactory extends Factory
{
    /** The columns a draft holds empty, set after the line for a budget asked for in another status. */
    private const array DECIDED = ['status', 'submitted_by_user_id', 'submitted_at', 'decision', 'decided_by_user_id', 'decided_at', 'decision_reason', 'superseded_at'];

    protected $model = Budget::class;

    /** @var WeakMap<Budget, array<string, mixed>>|null The decided columns of each budget made in another status. */
    private static ?WeakMap $later = null;

    public function configure(): static
    {
        return $this->afterMaking(function (Budget $budget): void {
            if ($budget->status === BudgetStatus::Draft) {
                return;
            }
            self::later()[$budget] = array_intersect_key($budget->getAttributes(), array_flip(self::DECIDED));
            foreach (self::DECIDED as $column) {
                $budget->setAttribute($column, null);
            }
            $budget->status = BudgetStatus::Draft;
        })->afterCreating(function (Budget $budget): void {
            BudgetLine::factory()->create(['budget_id' => $budget->id, 'amount' => $budget->total_amount]);
            $later = self::later()[$budget] ?? null;
            if ($later !== null) {
                unset(self::later()[$budget]);
                $budget->forceFill($later)->save();
            }
        });
    }

    /** @return WeakMap<Budget, array<string, mixed>> */
    private static function later(): WeakMap
    {
        return self::$later ??= new WeakMap;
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

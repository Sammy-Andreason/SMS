<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\BudgetLineFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a budget (plan G3, M8; Draft): an amount on an income or expense account for the budget's year
 * (`fiscal_period_id` null, spread over its months: BudgetSpread) or for one of its months. An account has one yearly
 * line or monthly lines, never both. `is_deduction` marks an amount that reads below nothing on the account's normal
 * side, as fee concessions (4100) do on income. Rewritten by SaveBudget while its budget is a draft, held after
 * (BudgetTriggers).
 *
 * @property string $id
 * @property string $school_id
 * @property string $budget_id
 * @property string $account_id
 * @property string|null $fiscal_period_id
 * @property Money $amount its size
 * @property bool $is_deduction
 * @property-read Budget $budget
 * @property-read LedgerAccount $account
 * @property-read FiscalPeriod|null $period
 */
#[Fillable(['budget_id', 'account_id', 'fiscal_period_id', 'amount', 'is_deduction'])]
#[Classified(DataClass::Draft)]
#[UseFactory(BudgetLineFactory::class)]
class BudgetLine extends Model
{
    /** @use HasFactory<BudgetLineFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'budget_lines';

    /** @return BelongsTo<Budget, $this> */
    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return BelongsTo<FiscalPeriod, $this> */
    public function period(): BelongsTo
    {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    /** Its figure on the account's normal side: its amount, or below nothing for a deduction. */
    public function figure(): Money
    {
        return $this->is_deduction ? Money::zero()->minusAllowingNegative($this->amount) : $this->amount;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class,
            'is_deduction' => 'boolean',
        ];
    }
}

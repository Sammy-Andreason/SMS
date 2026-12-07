<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Database\Factories\BankStatementLineFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a bank statement (design 3.10; plan F2), insert-only: the bank's date, what it says, its reference and
 * the reference's key (ReferenceKey), money in or money out, the running balance the bank printed with its sign, and
 * the hash that keeps it from being imported twice (Calculation\LineHash). Written by ImportStatement only, in bulk
 * (Queries\StatementLines).
 *
 * @property string $id
 * @property string $school_id
 * @property string $bank_statement_id
 * @property string $bank_account_id
 * @property int $line_no
 * @property CarbonImmutable $txn_date
 * @property string $description
 * @property string|null $reference
 * @property string|null $reference_key
 * @property Money $money_in_amount
 * @property Money $money_out_amount
 * @property Money|null $balance_amount
 * @property BalanceSign|null $balance_sign
 * @property string $line_hash
 */
#[Fillable(['bank_statement_id', 'bank_account_id', 'line_no', 'txn_date', 'description', 'reference', 'reference_key', 'money_in_amount', 'money_out_amount', 'balance_amount', 'balance_sign', 'line_hash'])]
#[Classified(DataClass::Fact)]
#[UseFactory(BankStatementLineFactory::class)]
class BankStatementLine extends Model
{
    /** @use HasFactory<BankStatementLineFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'bank_statement_lines';

    /** @return BelongsTo<BankStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    /**
     * The line's side on its bank's ledger account, as the Ledger's Side value (a model imports no other module):
     * `debit` for money in, `credit` for money out.
     *
     * @return 'debit'|'credit'
     */
    public function side(): string
    {
        return $this->money_in_amount->isPositive() ? 'debit' : 'credit';
    }

    /** What the line moved: its money in or its money out. */
    public function amount(): Money
    {
        return $this->money_in_amount->plus($this->money_out_amount);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'txn_date' => 'immutable_date',
            'money_in_amount' => MoneyCast::class,
            'money_out_amount' => MoneyCast::class,
            'balance_amount' => MoneyCast::class,
            'balance_sign' => BalanceSign::class,
        ];
    }
}

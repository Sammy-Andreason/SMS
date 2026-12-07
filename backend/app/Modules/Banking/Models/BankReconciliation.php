<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Database\Factories\BankReconciliationFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\Models\User;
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
 * A bank (its details row) reconciled as of a day, the last day of a statement (design 3.10; plan F4, D43): the
 * statement's balance, the books' balance, the receipts and payments not yet on the statement, the statement's money in
 * and out not yet in the books, and the difference, always nothing. An insert-only Fact written by
 * CompleteReconciliation; the latest for a bank and day stands (Queries\ReconciliationReads::standing()). It is in doubt
 * once a match it counted is undone or its entry voided, or a statement line up to its day is unmatched or was imported
 * since (Queries\MatchReads::inDoubt()).
 *
 * @property string $id
 * @property string $school_id
 * @property string $bank_account_id
 * @property CarbonImmutable $as_of
 * @property Money $statement_balance_amount
 * @property BalanceSign $statement_sign
 * @property Money $ledger_balance_amount the size of the books' balance
 * @property BalanceSign $ledger_sign
 * @property Money $uncleared_in_amount
 * @property Money $uncleared_out_amount
 * @property Money $unmatched_in_amount
 * @property Money $unmatched_out_amount
 * @property Money $difference_amount
 * @property string $completed_by_user_id
 * @property CarbonImmutable $completed_at
 * @property-read BankAccount $bankAccount
 * @property-read User $completedBy
 */
#[Fillable(['bank_account_id', 'as_of', 'statement_balance_amount', 'statement_sign', 'ledger_balance_amount', 'ledger_sign', 'uncleared_in_amount', 'uncleared_out_amount', 'unmatched_in_amount', 'unmatched_out_amount', 'difference_amount', 'completed_by_user_id', 'completed_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(BankReconciliationFactory::class)]
class BankReconciliation extends Model
{
    /** @use HasFactory<BankReconciliationFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'bank_reconciliations';

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** @return BelongsTo<User, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }

    /**
     * What the audit event of its completion says of it.
     *
     * @return array<string, int|string>
     */
    public function auditFacts(): array
    {
        return [
            'as_of' => $this->as_of->toDateString(),
            'statement_balance' => $this->statement_sign->signed($this->statement_balance_amount)->chhetrum,
            'ledger_balance' => $this->ledger_sign->signed($this->ledger_balance_amount)->chhetrum,
            'uncleared_in' => $this->uncleared_in_amount->chhetrum,
            'uncleared_out' => $this->uncleared_out_amount->chhetrum,
            'unmatched_in' => $this->unmatched_in_amount->chhetrum,
            'unmatched_out' => $this->unmatched_out_amount->chhetrum,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'as_of' => 'immutable_date',
            'statement_balance_amount' => MoneyCast::class,
            'statement_sign' => BalanceSign::class,
            'ledger_balance_amount' => MoneyCast::class,
            'ledger_sign' => BalanceSign::class,
            'uncleared_in_amount' => MoneyCast::class,
            'uncleared_out_amount' => MoneyCast::class,
            'unmatched_in_amount' => MoneyCast::class,
            'unmatched_out_amount' => MoneyCast::class,
            'difference_amount' => MoneyCast::class,
            'completed_at' => 'immutable_datetime',
        ];
    }
}

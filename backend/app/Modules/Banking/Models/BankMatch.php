<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\Database\Factories\BankMatchFactory;
use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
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
 * This much of a bank statement line paired with a journal line on its bank's ledger account (design 3.10, A9; plan
 * F3a, M3). A voidable Fact (A4): frozen once written, but a proposal moves to confirmed (who and when, set once) and
 * the void columns are set once together. Made by RunMatcher (by reference, confirmed; by amount, proposed) and
 * MatchByHand (confirmed), confirmed by ConfirmMatch, voided by VoidMatch. The journal line is named by id only (only
 * the Ledger reads journal lines: Ledger\Contracts\MoneyLines). A match posts nothing.
 *
 * @property string $id
 * @property string $school_id
 * @property string $bank_statement_line_id
 * @property string $bank_account_id
 * @property string $ledger_account_id the bank's ledger account
 * @property string $side the Ledger's Side value: `debit` for a money-in line, `credit` for a money-out line (a model
 *                        imports no other module, so it is kept as written)
 * @property string $journal_line_id
 * @property Money $amount
 * @property MatchMethod $method
 * @property MatchStatus $status
 * @property string|null $confirmed_by_user_id none when the matcher confirmed it by reference
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read BankStatementLine $statementLine
 */
#[Fillable(['bank_statement_line_id', 'bank_account_id', 'ledger_account_id', 'side', 'journal_line_id', 'amount', 'method', 'status', 'confirmed_by_user_id', 'confirmed_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(BankMatchFactory::class)]
class BankMatch extends Model
{
    /** @use HasFactory<BankMatchFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'bank_matches';

    /** A person confirmed a match: a proposal (ConfirmMatch) or one made by hand (MatchByHand), one event each. */
    public const string CONFIRMED = 'banking.match.confirmed';

    /**
     * A new match of $amount of the statement line $lineId of $bank (its details row) against $journalLineId, on $side
     * (the Ledger's Side value), made $method and standing $status: confirmed now, by $userId (none when the matcher
     * confirms by reference), when $status is confirmed. Not saved.
     */
    public static function pairing(BankAccount $bank, string $lineId, string $side, string $journalLineId, Money $amount, MatchMethod $method, MatchStatus $status, ?string $userId): self
    {
        $confirmed = $status === MatchStatus::Confirmed;

        return new self([
            'bank_statement_line_id' => $lineId,
            'bank_account_id' => $bank->id,
            'ledger_account_id' => $bank->ledger_account_id,
            'side' => $side,
            'journal_line_id' => $journalLineId,
            'amount' => $amount,
            'method' => $method,
            'status' => $status,
            'confirmed_by_user_id' => $confirmed ? $userId : null,
            'confirmed_at' => $confirmed ? now() : null,
        ]);
    }

    /**
     * What an audit event of the match says of it.
     *
     * @return array{method: string, status: string, amount: int, bank_statement_line_id: string, journal_line_id: string}
     */
    public function auditFacts(): array
    {
        return [
            'method' => $this->method->value,
            'status' => $this->status->value,
            'amount' => $this->amount->chhetrum,
            'bank_statement_line_id' => $this->bank_statement_line_id,
            'journal_line_id' => $this->journal_line_id,
        ];
    }

    protected function voidedNoteKey(): string
    {
        return 'banking.voided_note';
    }

    /** @return BelongsTo<BankStatementLine, $this> */
    public function statementLine(): BelongsTo
    {
        return $this->belongsTo(BankStatementLine::class, 'bank_statement_line_id');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class,
            'method' => MatchMethod::class,
            'status' => MatchStatus::class,
            'confirmed_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Database\Factories\BankStatementImportFactory;
use App\Modules\Banking\Parsers\StatementBalances;
use App\Modules\Banking\StatementImportStatus;
use App\Modules\Banking\Support\StatementPeriod;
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
use Illuminate\Support\Carbon;

/**
 * A statement of more than ImportStatement::IN_REQUEST_MAX lines, stored and waiting for ImportBankStatementJob (plan
 * F2), as the student and opening balances imports keep theirs: the stored file, the balances the accountant typed
 * when the format has no balance cells, who uploaded it; then imported (its statement) or failed, its errors (row
 * number => messages, 0 for the file as a whole) shown to the person who imported it. Draft: working state, not
 * audited (the statement it makes is).
 *
 * @property string $id
 * @property string $school_id
 * @property string $bank_account_id
 * @property string $file_id
 * @property string $file_sha256
 * @property Money|null $opening_balance_amount
 * @property BalanceSign|null $opening_sign
 * @property Money|null $closing_balance_amount
 * @property BalanceSign|null $closing_sign
 * @property string $uploaded_by_user_id
 * @property StatementImportStatus $status
 * @property array<int, list<string>> $errors
 * @property string|null $bank_statement_id
 * @property bool $overlap_confirmed the form's tick: new lines dated inside a period already imported are meant
 * @property int|null $overlap_confirmed_count how many such lines the tick confirmed (the file is the import's own)
 * @property CarbonImmutable|null $period_from the period confirmed on the form (Support\StatementPeriod)
 * @property CarbonImmutable|null $period_to
 * @property Carbon|null $dismissed_at a refused import cleared from the list by the person who imported it
 * @property Carbon $created_at
 */
#[Fillable(['bank_account_id', 'file_id', 'file_sha256', 'opening_balance_amount', 'opening_sign', 'closing_balance_amount', 'closing_sign', 'uploaded_by_user_id', 'status', 'errors', 'bank_statement_id', 'overlap_confirmed', 'overlap_confirmed_count', 'period_from', 'period_to', 'dismissed_at'])]
#[Classified(DataClass::Draft)]
#[UseFactory(BankStatementImportFactory::class)]
class BankStatementImport extends Model
{
    /** @use HasFactory<BankStatementImportFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'bank_statement_imports';

    /** The columns' defaults, so a new model reads as the row will. */
    protected $attributes = ['errors' => '{}', 'overlap_confirmed' => false];

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** The balances typed on the import form, or null when the format reads its own. */
    public function balances(): ?StatementBalances
    {
        return $this->opening_balance_amount === null || $this->opening_sign === null || $this->closing_balance_amount === null || $this->closing_sign === null
            ? null
            : new StatementBalances($this->opening_balance_amount, $this->opening_sign, $this->closing_balance_amount, $this->closing_sign);
    }

    /** The period confirmed on the import form, or null (a row queued before it was kept: the lines' own dates). */
    public function period(): ?StatementPeriod
    {
        return $this->period_from === null || $this->period_to === null ? null : new StatementPeriod($this->period_from, $this->period_to);
    }

    /**
     * Why it was refused, as lines for a screen: "Row 12: ..." for a row, the reason alone for the file as a whole.
     *
     * @return list<string>
     */
    public function errorLines(): array
    {
        $errors = $this->errors;
        ksort($errors);
        $lines = [];
        foreach ($errors as $row => $reasons) {
            foreach ($reasons as $reason) {
                $lines[] = $row === 0 ? $reason : (string) __('banking.statement.row', ['row' => (string) $row, 'reason' => $reason]);
            }
        }

        return $lines;
    }

    /**
     * Fails it with $errors (row number => messages; 0 for the file as a whole). The one way an import becomes failed.
     *
     * @param  array<int, list<string>>  $errors
     */
    public function fail(array $errors): void
    {
        $this->fill(['status' => StatementImportStatus::Failed, 'errors' => $errors])->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opening_balance_amount' => MoneyCast::class,
            'opening_sign' => BalanceSign::class,
            'closing_balance_amount' => MoneyCast::class,
            'closing_sign' => BalanceSign::class,
            'status' => StatementImportStatus::class,
            'errors' => 'array',
            'overlap_confirmed' => 'boolean',
            'overlap_confirmed_count' => 'integer',
            'period_from' => 'immutable_date',
            'period_to' => 'immutable_date',
            'dismissed_at' => 'datetime',
        ];
    }
}

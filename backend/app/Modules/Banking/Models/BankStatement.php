<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Database\Factories\BankStatementFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Files\Models\StoredFile;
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
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One bank statement file imported for one bank account (design 3.10; plan F2), written once by ImportStatement and
 * never changed: its period, its opening and closing balances with their signs, the stored file and its SHA-256, who
 * imported it and when, how many lines the file held and how many were new (the rest were already imported with an
 * earlier statement). Its lines are the new ones (BankStatementLine).
 *
 * @property string $id
 * @property string $school_id
 * @property string $bank_account_id the details row (BankAccount), not the ledger account
 * @property CarbonImmutable $period_from
 * @property CarbonImmutable $period_to
 * @property Money $opening_balance_amount
 * @property BalanceSign $opening_sign
 * @property Money $closing_balance_amount
 * @property BalanceSign $closing_sign
 * @property string $file_id
 * @property string $file_sha256
 * @property string $imported_by_user_id
 * @property CarbonImmutable $imported_at
 * @property int $line_count
 * @property int $new_line_count
 */
#[Fillable(['bank_account_id', 'period_from', 'period_to', 'opening_balance_amount', 'opening_sign', 'closing_balance_amount', 'closing_sign', 'file_id', 'file_sha256', 'imported_by_user_id', 'imported_at', 'line_count', 'new_line_count'])]
#[Classified(DataClass::Fact)]
#[UseFactory(BankStatementFactory::class)]
class BankStatement extends Model
{
    /** @use HasFactory<BankStatementFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'bank_statements';

    /** @return BelongsTo<BankAccount, $this> */
    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    /** @return BelongsTo<User, $this> */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by_user_id');
    }

    /** @return HasMany<BankStatementLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class);
    }

    /** The opening balance as a screen shows it, with its sign. */
    public function openingShown(): string
    {
        return $this->opening_sign->shown($this->opening_balance_amount);
    }

    /** The closing balance as a screen shows it, with its sign. */
    public function closingShown(): string
    {
        return $this->closing_sign->shown($this->closing_balance_amount);
    }

    /** How many of the file's lines were already imported with an earlier statement. */
    public function knownLineCount(): int
    {
        return $this->line_count - $this->new_line_count;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_from' => 'immutable_date',
            'period_to' => 'immutable_date',
            'opening_balance_amount' => MoneyCast::class,
            'opening_sign' => BalanceSign::class,
            'closing_balance_amount' => MoneyCast::class,
            'closing_sign' => BalanceSign::class,
            'imported_at' => 'immutable_datetime',
            'line_count' => 'integer',
            'new_line_count' => 'integer',
        ];
    }
}

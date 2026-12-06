<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\Database\Factories\BankAccountFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The details of one bank of the school's chart (design 3.10; plan F1, M12): a ledger account of money kind bank, the
 * bank's name and branch, the account number, and (F2) the statement format. One row per bank account, made by
 * EnsureBankAccounts, changed by SaveBankAccount. The account number is encrypted at rest, hidden from serialising,
 * redacted in the audit log (Auditable) and never shown: screens show its ending (`account_no_last4`).
 *
 * @property string $id
 * @property string $school_id
 * @property string $ledger_account_id
 * @property string $bank_name
 * @property string|null $branch
 * @property string|null $account_no
 * @property string|null $account_no_last4 the number's ending, in clear, for display (Platform\Support\LastDigits)
 * @property string $parser_key the statement reader (F2; `mapped`: a saved column map)
 * @property array<string, mixed> $parser_options
 * @property CarbonImmutable|null $archived_at
 */
#[Hidden(['account_no'])]
#[Fillable(['ledger_account_id', 'bank_name', 'branch', 'account_no', 'account_no_last4', 'parser_key', 'parser_options', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(BankAccountFactory::class)]
class BankAccount extends Model
{
    /** @use HasFactory<BankAccountFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'bank_accounts';

    /** @var array<string, mixed> */
    protected $attributes = ['parser_key' => 'mapped', 'parser_options' => '{}'];

    /** Whether a statement format is saved (the import reads with it). */
    public function hasFormat(): bool
    {
        return $this->parser_options !== [];
    }

    /** Whether the saved format reads the opening and closing balances from the file (else they are typed). */
    public function readsBalances(): bool
    {
        return is_array($this->parser_options['opening'] ?? null);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['account_no' => 'encrypted', 'parser_options' => 'array', 'archived_at' => 'immutable_datetime'];
    }
}

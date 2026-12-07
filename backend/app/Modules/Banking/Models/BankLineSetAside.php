<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\Database\Factories\BankLineSetAsideFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A bank statement line set aside (Phase F review I-4): one that should not be there, a line doubled by an overlapping
 * import, taken out of matching, of the unmatched reads and of the figures (Queries\LinesInBooks), with the reason.
 * A voidable Fact (A4): frozen once written, the void columns set once together; a void puts the line back. Made by
 * SetLineAside, voided by VoidLineSetAside. One standing per line.
 *
 * @property string $id
 * @property string $school_id
 * @property string $bank_statement_line_id
 * @property string $bank_account_id
 * @property string $reason
 * @property string $set_aside_by_user_id
 * @property CarbonImmutable $set_aside_at
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read BankStatementLine $statementLine
 * @property-read User $setAsideBy
 */
#[Fillable(['bank_statement_line_id', 'bank_account_id', 'reason', 'set_aside_by_user_id', 'set_aside_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(BankLineSetAsideFactory::class)]
class BankLineSetAside extends Model
{
    /** @use HasFactory<BankLineSetAsideFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'bank_line_set_asides';

    /**
     * What an audit event of it says.
     *
     * @return array{bank_statement_line_id: string, bank_account_id: string}
     */
    public function auditFacts(): array
    {
        return ['bank_statement_line_id' => $this->bank_statement_line_id, 'bank_account_id' => $this->bank_account_id];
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
    public function setAsideBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'set_aside_by_user_id');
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
            'set_aside_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}

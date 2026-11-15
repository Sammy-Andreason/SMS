<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Database\Factories\JournalLineFactory;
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
 * One line of a posted journal (ARCHITECTURE 4.1): one side, on a postable account of the school, with the party
 * its account needs. Insert-only; only Modules\Ledger references it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $journal_id
 * @property int $line_no
 * @property string $account_id
 * @property Money $debit_amount
 * @property Money $credit_amount
 * @property PartyKind|null $party_kind
 * @property string|null $party_id
 * @property string|null $memo
 */
#[Fillable(['journal_id', 'line_no', 'account_id', 'debit_amount', 'credit_amount', 'party_kind', 'party_id', 'memo'])]
#[Classified(DataClass::Fact)]
#[UseFactory(JournalLineFactory::class)]
class JournalLine extends Model
{
    /** @use HasFactory<JournalLineFactory> */
    use BelongsToSchool, HasFactory;

    /**
     * @return BelongsTo<Journal, $this>
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }

    /**
     * @return BelongsTo<LedgerAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** The party the line carries (both columns, or neither: the lines trigger). */
    public function party(): ?PartyRef
    {
        return $this->party_kind === null || $this->party_id === null ? null : new PartyRef($this->party_kind, $this->party_id);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'debit_amount' => MoneyCast::class,
            'credit_amount' => MoneyCast::class,
            'party_kind' => PartyKind::class,
        ];
    }
}

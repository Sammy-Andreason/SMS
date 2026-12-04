<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Database\Factories\JournalDraftLineFactory;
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
 * One line of a manual journal draft (plan M8; Draft): rewritten by SaveJournalDraft while its draft is a draft, and
 * held as it is after (DraftTriggers). One side each; a party (both columns, or neither) for a control account.
 *
 * @property string $id
 * @property string $school_id
 * @property string $journal_draft_id
 * @property int $line_no
 * @property string $account_id
 * @property Money $debit_amount
 * @property Money $credit_amount
 * @property PartyKind|null $party_kind
 * @property string|null $party_id
 * @property string|null $memo
 * @property-read LedgerAccount $account
 */
#[Fillable(['journal_draft_id', 'line_no', 'account_id', 'debit_amount', 'credit_amount', 'party_kind', 'party_id', 'memo'])]
#[Classified(DataClass::Draft)]
#[UseFactory(JournalDraftLineFactory::class)]
class JournalDraftLine extends Model
{
    /** @use HasFactory<JournalDraftLineFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'journal_draft_lines';

    /** @return BelongsTo<JournalDraft, $this> */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(JournalDraft::class, 'journal_draft_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** The party the line carries, or none. */
    public function party(): ?PartyRef
    {
        return $this->party_kind === null || $this->party_id === null ? null : new PartyRef($this->party_kind, $this->party_id);
    }

    public function side(): Side
    {
        return $this->debit_amount->isPositive() ? Side::Debit : Side::Credit;
    }

    /** The line's amount, on whichever side it is. */
    public function amount(): Money
    {
        return $this->debit_amount->isPositive() ? $this->debit_amount : $this->credit_amount;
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

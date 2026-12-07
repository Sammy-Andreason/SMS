<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Database\Factories\OutstandingListFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One bank's outstanding items at switch-over (Phase F review I-3): the bank's own statement balance that day, and the
 * items (OutstandingItem) the old books held and the bank had not yet: each posts a journal of its own on the bank
 * against Opening balance equity, and the list one more, kind opening, for their net, so the bank's cleared opening is
 * the statement balance. A voidable Fact: frozen once written, the void columns set once together; a void reverses
 * every journal it posted. Made by RecordOutstandingItems, voided by VoidOutstandingItems. One standing per bank.
 *
 * @property string $id
 * @property string $school_id
 * @property string $account_id
 * @property Money $statement_amount
 * @property Side $statement_side
 * @property string $recorded_by_user_id
 * @property CarbonImmutable $recorded_at
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read LedgerAccount $account
 * @property-read Collection<int, OutstandingItem> $items
 */
#[Fillable(['account_id', 'statement_amount', 'statement_side', 'recorded_by_user_id', 'recorded_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(OutstandingListFactory::class)]
class OutstandingList extends Model
{
    /** @use HasFactory<OutstandingListFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    /** The source type of the journal that carries the items' net back (kind opening): (SOURCE_TYPE, id, `posted`). */
    public const string SOURCE_TYPE = 'ledger.outstanding_list';

    protected $table = 'ledger_outstanding_lists';

    /** The statement balance with its sign: below zero when the bank was overdrawn. */
    public function statementBalance(): Money
    {
        return $this->statement_side === Side::Debit ? $this->statement_amount : Money::zero()->minusAllowingNegative($this->statement_amount);
    }

    /**
     * What an audit event of it says.
     *
     * @return array{account_id: string, statement_balance: int}
     */
    public function auditFacts(): array
    {
        return ['account_id' => $this->account_id, 'statement_balance' => $this->statementBalance()->chhetrum];
    }

    protected function voidedNoteKey(): string
    {
        return 'ledger.outstanding.voided_note';
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /** @return HasMany<OutstandingItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OutstandingItem::class, 'outstanding_list_id')->orderBy('line_no');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'statement_amount' => MoneyCast::class,
            'statement_side' => Side::class,
            'recorded_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}

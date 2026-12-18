<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An account of the school's chart (ARCHITECTURE 4.1, amendment A1). A group (not postable) gathers accounts under
 * it; a money account (money_kind) is where money is received and paid; a control account carries a party on its
 * lines. Archived, never deleted (ArchiveAccount, RestoreAccount).
 *
 * @property string $id
 * @property string $school_id
 * @property string $code
 * @property string $name
 * @property AccountType $type
 * @property string|null $parent_id
 * @property bool $is_postable
 * @property bool $is_control
 * @property PartyKind|null $party_kind
 * @property string|null $system_key
 * @property MoneyKind|null $money_kind
 * @property CashFlowActivity|null $cash_flow_activity
 * @property Carbon|null $archived_at
 */
#[Fillable(['code', 'name', 'type', 'parent_id', 'is_postable', 'is_control', 'party_kind', 'system_key', 'money_kind', 'cash_flow_activity', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(LedgerAccountFactory::class)]
class LedgerAccount extends Model
{
    /** @use HasFactory<LedgerAccountFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $attributes = ['is_control' => false];

    /**
     * Whether any of $accountIds is a control account (receivable, advance, payable: is_control), live or not: what
     * a manual journal may touch only with the principal's override (Review Focus 6).
     *
     * @param  list<string>  $accountIds
     */
    public static function anyControl(array $accountIds): bool
    {
        return $accountIds !== [] && self::query()->whereKey($accountIds)->where('is_control', true)->exists();
    }

    /**
     * The first of $codes, in their order, that no account of the school has, archived or not; null when all are taken.
     *
     * @param  list<string>  $codes
     */
    public static function firstFreeCode(array $codes): ?string
    {
        $taken = self::query()->whereIn('code', $codes)->get(['code'])->map(fn (self $account): string => $account->code)->all();

        return array_values(array_diff($codes, $taken))[0] ?? null;
    }

    /** Whether a line may post to it now: live and not a group (the postable() scope, for one loaded account). */
    public function takesPostings(): bool
    {
        return $this->is_postable && $this->archived_at === null;
    }

    /** The account as screens and reports name it: `1100 Bank account 1`. */
    public function label(): string
    {
        return $this->code.' '.$this->name;
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * Accounts not archived.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function live(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * Accounts a line may post to: live, and not a group.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function postable(Builder $query): void
    {
        $query->whereNull('archived_at')->where('is_postable', true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'is_postable' => 'boolean',
            'is_control' => 'boolean',
            'party_kind' => PartyKind::class,
            'money_kind' => MoneyKind::class,
            'cash_flow_activity' => CashFlowActivity::class,
            'archived_at' => 'datetime',
        ];
    }
}

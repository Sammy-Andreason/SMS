<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountFilterKind;
use App\Modules\Ledger\Contracts\AccountOption;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Database\Transactions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/** ChartAccounts over the current school's ledger_accounts and ledger_account_mappings. */
final readonly class LedgerChartAccounts implements ChartAccounts
{
    public function idForSystemKey(string $key): ?string
    {
        $id = LedgerAccount::query()->live()->where('system_key', $key)->value('id');

        return is_string($id) ? $id : null;
    }

    public function idForMapping(string $key): ?string
    {
        return $this->idsForMappings([$key])[$key] ?? null;
    }

    public function idsForMappings(array $keys): array
    {
        $ids = [];
        foreach (AccountMapping::query()
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_account_mappings.account_id')
            ->whereIn('ledger_account_mappings.mapping_key', array_values(array_unique($keys)))
            ->whereNull('ledger_accounts.archived_at')
            ->get(['ledger_account_mappings.mapping_key', 'ledger_account_mappings.account_id']) as $mapping) {
            $ids[$mapping->mapping_key] = $mapping->account_id;
        }

        return $ids;
    }

    public function postable(AccountFilter $filter): array
    {
        return array_values(self::filtered($filter)->orderBy('code')->get()
            ->map(fn (LedgerAccount $account): AccountOption => new AccountOption($account->id, $account->code, $account->name))
            ->all());
    }

    public function isPostable(string $accountId, ?AccountFilter $filter = null): bool
    {
        return Str::isUuid($accountId) && self::filtered($filter ?? AccountFilter::any())->whereKey($accountId)->exists();
    }

    public function lockPostable(string $accountId, ?AccountFilter $filter = null): bool
    {
        Transactions::requireTransaction('ChartAccounts::lockPostable()');

        return Str::isUuid($accountId) && self::filtered($filter ?? AccountFilter::any())->whereKey($accountId)->sharedLock()->first() !== null;
    }

    public function labels(array $accountIds): array
    {
        $labels = [];
        foreach (LedgerAccount::query()->whereKey(array_values(array_filter($accountIds, Str::isUuid(...))))->orderBy('code')->get() as $account) {
            $labels[$account->id] = $account->label();
        }

        return $labels;
    }

    /**
     * The live postable accounts $filter lets through: of a type; for a purchase, an expense or an asset that is
     * neither money nor control; for a counter account, any type that is neither money nor control.
     *
     * @return Builder<LedgerAccount>
     */
    private static function filtered(AccountFilter $filter): Builder
    {
        $query = LedgerAccount::query()->postable();

        return match ($filter->kind) {
            AccountFilterKind::Any => $query,
            AccountFilterKind::Type => $query->where('type', $filter->type),
            AccountFilterKind::Purchase => $query->where(fn (Builder $query) => $query
                ->where('type', AccountType::Expense)
                ->orWhere(fn (Builder $asset) => self::neitherMoneyNorControl($asset->where('type', AccountType::Asset)))),
            AccountFilterKind::Counter => self::neitherMoneyNorControl($query),
        };
    }

    /**
     * @param  Builder<LedgerAccount>  $query
     * @return Builder<LedgerAccount>
     */
    private static function neitherMoneyNorControl(Builder $query): Builder
    {
        return $query->whereNull('money_kind')->where('is_control', false);
    }
}

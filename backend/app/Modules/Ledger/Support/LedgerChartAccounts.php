<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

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

    public function postable(AccountType $type): array
    {
        return array_values(LedgerAccount::query()->postable()->where('type', $type)->orderBy('code')->get()
            ->map(fn (LedgerAccount $account): AccountOption => new AccountOption($account->id, $account->code, $account->name))
            ->all());
    }

    public function isPostable(string $accountId, ?AccountType $type = null): bool
    {
        return self::postableRow($accountId, $type)?->exists() ?? false;
    }

    public function lockPostable(string $accountId, ?AccountType $type = null): bool
    {
        Transactions::requireTransaction('ChartAccounts::lockPostable()');

        return self::postableRow($accountId, $type)?->sharedLock()->first() !== null;
    }

    public function labels(array $accountIds): array
    {
        $labels = [];
        foreach (LedgerAccount::query()->whereKey(array_values(array_filter($accountIds, Str::isUuid(...))))->orderBy('code')->get() as $account) {
            $labels[$account->id] = $account->label();
        }

        return $labels;
    }

    public function purchaseAccounts(): array
    {
        return array_values(self::purchasable()->orderBy('code')->get()
            ->map(fn (LedgerAccount $account): AccountOption => new AccountOption($account->id, $account->code, $account->name))
            ->all());
    }

    public function lockPurchaseAccount(string $accountId): bool
    {
        Transactions::requireTransaction('ChartAccounts::lockPurchaseAccount()');

        return Str::isUuid($accountId) && self::purchasable()->whereKey($accountId)->sharedLock()->first() !== null;
    }

    /**
     * The live postable accounts a bill may be charged to: an expense, or an asset that is neither money nor control.
     *
     * @return Builder<LedgerAccount>
     */
    private static function purchasable(): Builder
    {
        return LedgerAccount::query()->postable()->where(fn (Builder $query) => $query
            ->where('type', AccountType::Expense)
            ->orWhere(fn (Builder $asset) => $asset->where('type', AccountType::Asset)->whereNull('money_kind')->where('is_control', false)));
    }

    /**
     * The live postable account $accountId (of $type, when given); null for an id that is no uuid, which no row has.
     *
     * @return Builder<LedgerAccount>|null
     */
    private static function postableRow(string $accountId, ?AccountType $type): ?Builder
    {
        return Str::isUuid($accountId)
            ? LedgerAccount::query()->postable()->whereKey($accountId)->when($type !== null, fn (Builder $query) => $query->where('type', $type))
            : null;
    }
}

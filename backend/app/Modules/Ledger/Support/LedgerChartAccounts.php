<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountOption;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Database\NotInTransaction;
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
        $id = AccountMapping::query()
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_account_mappings.account_id')
            ->where('ledger_account_mappings.mapping_key', $key)
            ->whereNull('ledger_accounts.archived_at')
            ->value('ledger_account_mappings.account_id');

        return is_string($id) ? $id : null;
    }

    public function postable(AccountType $type): array
    {
        return array_values(LedgerAccount::query()->live()->where('is_postable', true)->where('type', $type)->orderBy('code')->get()
            ->map(fn (LedgerAccount $account): AccountOption => new AccountOption($account->id, $account->code, $account->name))
            ->all());
    }

    public function isPostable(string $accountId, ?AccountType $type = null): bool
    {
        return Str::isUuid($accountId) && self::postableRow($accountId, $type)->exists();
    }

    public function lockPostable(string $accountId, ?AccountType $type = null): bool
    {
        if (! Transactions::inTransaction()) {
            throw NotInTransaction::make('ChartAccounts::lockPostable()');
        }

        return Str::isUuid($accountId) && self::postableRow($accountId, $type)->sharedLock()->first() !== null;
    }

    /** @return Builder<LedgerAccount> */
    private static function postableRow(string $accountId, ?AccountType $type): Builder
    {
        return LedgerAccount::query()->live()->whereKey($accountId)->where('is_postable', true)
            ->when($type !== null, fn (Builder $query) => $query->where('type', $type));
    }
}

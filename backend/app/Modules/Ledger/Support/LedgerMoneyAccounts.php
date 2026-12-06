<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\MoneyAccountOption;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Http\FieldError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use LogicException;

/** MoneyAccounts over the current school's ledger_accounts. */
final readonly class LedgerMoneyAccounts implements MoneyAccounts
{
    public function list(?MoneyKind $kind = null): array
    {
        return array_values(self::money($kind)->orderBy('code')->get()
            ->map(fn (LedgerAccount $account): MoneyAccountOption => new MoneyAccountOption($account->id, $account->code, $account->name, $account->money_kind ?? throw new LogicException('A money account has a money kind.')))
            ->all());
    }

    public function isMoneyAccount(string $accountId, MoneyKind|array|null $kind = null): bool
    {
        return Str::isUuid($accountId) && self::money($kind)->whereKey($accountId)->exists();
    }

    public function names(?MoneyKind $kind = null): array
    {
        return array_column($this->list($kind), 'name', 'id');
    }

    public function assertTakes(string $accountId, MoneyKind|array|null $kind, FieldError $invalid, FieldError $wrongKind): void
    {
        if (! $this->isMoneyAccount($accountId)) {
            throw $invalid;
        }
        if (! $this->isMoneyAccount($accountId, $kind)) {
            throw $wrongKind;
        }
    }

    /**
     * @param  MoneyKind|list<MoneyKind>|null  $kind  one kind, any of several, or any; an empty list is refused
     * @return Builder<LedgerAccount>
     */
    private static function money(MoneyKind|array|null $kind): Builder
    {
        $kinds = match (true) {
            $kind === null => null,
            $kind === [] => throw new LogicException('A money account was asked for of an empty list of kinds: name a kind, or none for any.'),
            is_array($kind) => array_map(fn (MoneyKind $one): string => $one->value, $kind),
            default => [$kind->value],
        };

        return LedgerAccount::query()->postable()->whereNotNull('money_kind')
            ->when($kinds !== null, fn (Builder $query) => $query->whereIn('money_kind', $kinds ?? []));
    }
}

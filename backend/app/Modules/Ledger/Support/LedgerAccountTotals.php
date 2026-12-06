<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Calculation\NormalSide;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\DailyMovements;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\BalanceQueries;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

/**
 * AccountTotals from journal_lines (C14). The account is read whether archived or not: an archived account keeps its
 * lines. Row-level security keeps the read to the current school, so another school's account is not found.
 */
final readonly class LedgerAccountTotals implements AccountTotals
{
    public function net(string $accountId, CarbonImmutable $from, CarbonImmutable $to): Money
    {
        $totals = self::totals($accountId, $from, $to, null);

        return $totals === null ? Money::zero() : NormalSide::net($totals['type'], $totals['debit'], $totals['credit']);
    }

    public function balance(string $accountId, ?CarbonImmutable $asOf = null): Money
    {
        $totals = self::totals($accountId, null, $asOf, null);

        return $totals === null ? Money::zero() : NormalSide::net($totals['type'], $totals['debit'], $totals['credit']);
    }

    public function dailyMovements(string $accountId, CarbonImmutable $from, ?CarbonImmutable $to = null): DailyMovements
    {
        if (! Str::isUuid($accountId)) {
            return new DailyMovements($from, Money::zero(), []);
        }
        // The account is looked up once, for its type, and the balance before $from read with it (E4 re-review N3).
        $type = self::account($accountId)->type;
        $days = [];
        foreach (BalanceQueries::dailyTotals($accountId, $from, $to) as $day => $totals) {
            $days[$day] = NormalSide::net($type, $totals['debit'], $totals['credit']);
        }
        $before = BalanceQueries::accountTotals($accountId, null, $from->subDay());

        return new DailyMovements($from, NormalSide::net($type, $before['debit'], $before['credit']), $days);
    }

    public function debits(string $accountId, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes = null): Money
    {
        return self::totals($accountId, $from, $to, $sourceTypes)['debit'] ?? Money::zero();
    }

    public function debitsByAccount(array $accountIds, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes = null): array
    {
        $ids = array_values(array_filter($accountIds, Str::isUuid(...)));
        $debits = BalanceQueries::debitsByAccount($ids, $from, $to, $sourceTypes);

        return array_combine($ids, array_map(fn (string $id): Money => $debits[$id] ?? Money::zero(), $ids));
    }

    public function labels(array $accountIds): array
    {
        $labels = [];
        foreach (LedgerAccount::query()->whereIn('id', array_values(array_filter($accountIds, Str::isUuid(...))))->orderBy('code')->get(['id', 'code', 'name']) as $account) {
            $labels[$account->id] = $account->label();
        }

        return $labels;
    }

    /**
     * The account's type and its lines' sums over the range, open at either end when null (of $sourceTypes' journals
     * only, when given); null for a text that is no uuid.
     *
     * @param  list<string>|null  $sourceTypes
     * @return array{type: AccountType, debit: Money, credit: Money}|null
     */
    private static function totals(string $accountId, ?CarbonImmutable $from, ?CarbonImmutable $to, ?array $sourceTypes): ?array
    {
        if (! Str::isUuid($accountId)) {
            return null;
        }

        return ['type' => self::account($accountId)->type, ...BalanceQueries::accountTotals($accountId, $from, $to, $sourceTypes)];
    }

    /** The account $accountId (a uuid) of the school, archived or not; another school's is a programming error. */
    private static function account(string $accountId): LedgerAccount
    {
        return LedgerAccount::query()->find($accountId, ['id', 'type'])
            ?? throw new LogicException("AccountTotals was asked for [{$accountId}], which is no account of the school.");
    }
}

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
        if (! Str::isUuid($accountId)) {
            return Money::zero();
        }
        $type = self::account($accountId)->type;
        $totals = BalanceQueries::accountBalance($accountId, $asOf);

        return NormalSide::net($type, $totals['debit'], $totals['credit']);
    }

    public function dailyMovements(string $accountId, CarbonImmutable $from, ?CarbonImmutable $to = null): DailyMovements
    {
        if (! Str::isUuid($accountId)) {
            return new DailyMovements($from, Money::zero(), []);
        }
        $type = self::account($accountId)->type;
        $days = [];
        foreach (BalanceQueries::dailyTotals($accountId, $from, $to) as $day => $totals) {
            $days[$day] = NormalSide::net($type, $totals['debit'], $totals['credit']);
        }

        return new DailyMovements($from, $this->balance($accountId, $from->subDay()), $days);
    }

    public function debits(string $accountId, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes = null): Money
    {
        return self::totals($accountId, $from, $to, $sourceTypes)['debit'] ?? Money::zero();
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
     * The account's type and its lines' sums over the range (of $sourceTypes' journals only, when given); null for a
     * text that is no uuid.
     *
     * @param  list<string>|null  $sourceTypes
     * @return array{type: AccountType, debit: Money, credit: Money}|null
     */
    private static function totals(string $accountId, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes): ?array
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

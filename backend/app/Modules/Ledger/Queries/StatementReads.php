<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Calculation\NormalSide;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The reads of the financial statements (design 8.1; plan G1): the accounts of some types and their figures, live
 * grouped queries over the posted lines of the current school, no stored balances (ARCHITECTURE 4.5). Every journal
 * counts, whatever its kind or source (an opening journal may carry the old books' income and expenditure), and
 * every account, archived or not, since an archived account keeps what was posted to it. Read only and lock free, so
 * a report may run them in its read-only snapshot.
 *
 * @phpstan-import-type StatementAccount from \App\Modules\Ledger\Calculation\StatementRows
 */
final class StatementReads
{
    /**
     * Every account of $types, groups and archived ones included, by code.
     *
     * @param  list<AccountType>  $types
     * @return list<StatementAccount>
     */
    public static function accounts(array $types): array
    {
        $rows = DB::table('ledger_accounts')
            ->whereIn('type', array_map(fn (AccountType $type): string => $type->value, $types))
            ->orderBy('code')
            ->selectRaw('id::text as id, code, name, parent_id::text as parent_id, type')
            ->get();

        $accounts = [];
        foreach ($rows as $row) {
            $parent = $row->parent_id ?? null;
            if (! is_string($row->id ?? null) || ! is_string($row->code ?? null) || ! is_string($row->name ?? null) || ! is_string($row->type ?? null) || ($parent !== null && ! is_string($parent))) {
                throw new LogicException('An account came back in another shape.');
            }
            $accounts[] = ['id' => $row->id, 'code' => $row->code, 'name' => $row->name, 'parent_id' => $parent, 'type' => AccountType::from($row->type)];
        }

        return $accounts;
    }

    /**
     * Each account of $types with lines on journals dated $from to $to: its movement on its normal side, by account id.
     * One grouped query.
     *
     * @param  list<AccountType>  $types
     * @return array<string, Money>
     */
    public static function movement(CarbonImmutable $from, CarbonImmutable $to, array $types): array
    {
        return self::nets(self::of($types)->whereBetween('j.entry_date', [$from->toDateString(), $to->toDateString()]));
    }

    /**
     * Each account of $types with lines on journals dated $asOf or before: its balance on its normal side, by account
     * id. One grouped query.
     *
     * @param  list<AccountType>  $types
     * @return array<string, Money>
     */
    public static function balances(CarbonImmutable $asOf, array $types): array
    {
        return self::nets(self::of($types)->where('j.entry_date', '<=', $asOf->toDateString()));
    }

    /**
     * Income and expenditure on journals dated $from (null: from the first) to $to, each on its normal side: the
     * balance sheet's surplus before the year and for the year. One query grouped by type.
     *
     * @return array{income: Money, expense: Money}
     */
    public static function incomeAndExpense(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        $query = self::of([AccountType::Income, AccountType::Expense])->where('j.entry_date', '<=', $to->toDateString());
        if ($from !== null) {
            $query->where('j.entry_date', '>=', $from->toDateString());
        }
        $totals = ['income' => Money::zero(), 'expense' => Money::zero()];
        foreach ($query->groupBy('a.type')->selectRaw('a.type, sum(l.debit_amount)::bigint as debit, sum(l.credit_amount)::bigint as credit')->get() as $row) {
            $debit = $row->debit ?? null;
            $credit = $row->credit ?? null;
            if (! in_array($row->type ?? null, ['income', 'expense'], true) || ! is_int($debit) || ! is_int($credit)) {
                throw new LogicException('A statement figure came back in another shape.');
            }
            $totals[$row->type] = NormalSide::net(AccountType::from($row->type), Money::chhetrum($debit), Money::chhetrum($credit));
        }

        return $totals;
    }

    /**
     * The first day of the financial year $asOf falls in: the last year to begin on or before it (so a day after the
     * last year made still counts as that year's), or null before the first year, when no journal can be dated.
     */
    public static function yearStart(CarbonImmutable $asOf): ?CarbonImmutable
    {
        $year = FiscalYear::query()->where('starts_on', '<=', $asOf->toDateString())->orderByDesc('starts_on')->first(['starts_on']);

        return $year?->starts_on;
    }

    /** The id of the account carrying system key $key, archived or not, or null when the chart has none. */
    public static function systemAccount(string $key): ?string
    {
        $id = DB::table('ledger_accounts')->where('system_key', $key)->selectRaw('id::text as id')->value('id');

        return is_string($id) ? $id : null;
    }

    /**
     * The lines on accounts of $types, joined to their journals and accounts.
     *
     * @param  list<AccountType>  $types
     */
    private static function of(array $types): Builder
    {
        return DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->join('ledger_accounts as a', fn (JoinClause $join) => $join->on('a.id', '=', 'l.account_id')->on('a.school_id', '=', 'l.school_id'))
            ->whereIn('a.type', array_map(fn (AccountType $type): string => $type->value, $types));
    }

    /** @return array<string, Money> */
    private static function nets(Builder $query): array
    {
        $rows = $query->groupBy('a.id', 'a.type')
            ->selectRaw('a.id::text as account_id, a.type, sum(l.debit_amount)::bigint as debit, sum(l.credit_amount)::bigint as credit')
            ->get();

        $nets = [];
        foreach ($rows as $row) {
            $debit = $row->debit ?? null;
            $credit = $row->credit ?? null;
            if (! is_string($row->account_id ?? null) || ! is_string($row->type ?? null) || ! is_int($debit) || ! is_int($credit)) {
                throw new LogicException('A statement figure came back in another shape.');
            }
            $nets[$row->account_id] = NormalSide::net(AccountType::from($row->type), Money::chhetrum($debit), Money::chhetrum($credit));
        }

        return $nets;
    }
}

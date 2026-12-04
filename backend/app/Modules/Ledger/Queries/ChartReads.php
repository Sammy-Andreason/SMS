<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Calculation\NormalSide;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Reads of the current school's chart for the chart of accounts and mappings screens (row-level security keeps them to it). */
final class ChartReads
{
    /**
     * Every account, archived ones too, as a tree: each top-level account by code, each followed by the accounts
     * under it by code, with its depth (0 at the top). Each with its balance today, from the lines of journals dated
     * today or before, signed by its normal side (NormalSide); a group's is the sum of the accounts under it (they
     * are of its type). One read of the accounts and one grouped read of the lines.
     *
     * @return list<array{account: LedgerAccount, depth: int, balance: Money}>
     */
    public static function tree(): array
    {
        $accounts = [];
        foreach (LedgerAccount::query()->orderBy('code')->get() as $account) {
            $accounts[$account->id] = $account;
        }
        $totals = self::totalsAsOf(app(SchoolClock::class)->today()->toDateString());

        $children = [];
        $roots = [];
        foreach ($accounts as $id => $account) {
            if ($account->parent_id !== null && isset($accounts[$account->parent_id])) {
                $children[$account->parent_id][] = $id;
            } else {
                $roots[] = $id;
            }
        }

        $rows = [];
        foreach ($roots as $id) {
            self::walk($id, 0, $accounts, $children, $totals, $rows);
        }

        return $rows;
    }

    /**
     * Adds $id's row to $rows, then its accounts' rows under it, and returns its balance (with theirs).
     *
     * @param  array<string, LedgerAccount>  $accounts
     * @param  array<string, list<string>>  $children
     * @param  array<string, array{int, int}>  $totals
     * @param  list<array{account: LedgerAccount, depth: int, balance: Money}>  $rows
     *
     * @param-out list<array{account: LedgerAccount, depth: int, balance: Money}>  $rows
     */
    private static function walk(string $id, int $depth, array $accounts, array $children, array $totals, array &$rows): Money
    {
        $account = $accounts[$id];
        $index = count($rows);
        $rows[] = ['account' => $account, 'depth' => $depth, 'balance' => Money::zero()];

        [$debit, $credit] = $totals[$id] ?? [0, 0];
        $balance = NormalSide::net($account->type, Money::chhetrum($debit), Money::chhetrum($credit));
        foreach ($children[$id] ?? [] as $child) {
            $balance = $balance->plus(self::walk($child, $depth + 1, $accounts, $children, $totals, $rows));
        }
        $rows[$index] = ['account' => $account, 'depth' => $depth, 'balance' => $balance];

        return $balance;
    }

    /**
     * Every account that takes entries, archived ones too, by code: id => "code name" (the journals' and the general
     * ledger's account choices).
     *
     * @return array<string, string>
     */
    public static function postableLabels(): array
    {
        $labels = [];
        foreach (LedgerAccount::query()->where('is_postable', true)->orderBy('code')->get() as $account) {
            $labels[$account->id] = $account->label();
        }

        return $labels;
    }

    /**
     * Of $accountIds, those with journal lines.
     *
     * @param  list<string>  $accountIds
     * @return list<string>
     */
    public static function withLines(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        $ids = [];
        foreach (DB::table('journal_lines')->whereIn('account_id', $accountIds)->distinct()->selectRaw('account_id::text as account_id')->get() as $row) {
            $ids[] = is_string($row->account_id ?? null) ? $row->account_id : throw new LogicException('An account id came back as no text.');
        }

        return $ids;
    }

    /**
     * The debits and credits of each account's lines from journals dated $asOf or before, by account id.
     *
     * @return array<string, array{int, int}>
     */
    private static function totalsAsOf(string $asOf): array
    {
        $rows = DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->where('j.entry_date', '<=', $asOf)
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id::text as account_id, coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            if (! is_string($row->account_id ?? null) || ! is_int($row->debit ?? null) || ! is_int($row->credit ?? null)) {
                throw new LogicException('An account total came back in another shape.');
            }
            $totals[$row->account_id] = [$row->debit, $row->credit];
        }

        return $totals;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The reads of the cash flow statement (design 8.3 with the B1 amendment; plan G2): live grouped queries over the
 * posted lines of the current school. A money account is one with a `money_kind`, archived or not.
 *
 * The journals counted are those dated in the range with at least one line on a money account, except the journals
 * that set the books up, which are not cash movements of the period: an opening journal (`kind = opening`), the
 * outstanding items at switch-over and the list carrying their net back (RecordOutstandingItems; an item's journal is
 * of kind normal, so it is known by its source type), and the reversal of any of these (a reversal keeps its original's
 * source type; an opening journal's is known through `reverses_journal_id`). Their money lines are "at the start"
 * (setUpMoney). Read only and lock free.
 *
 * @phpstan-import-type CashFlowLine from \App\Modules\Ledger\Calculation\CashFlow
 */
final class CashFlowReads
{
    /** The SQL of "the journal `j` has a line on a money account". */
    private const string HAS_MONEY = 'exists (select 1 from journal_lines ml join ledger_accounts ma on ma.id = ml.account_id and ma.school_id = ml.school_id
        where ml.journal_id = j.id and ml.school_id = j.school_id and ma.money_kind is not null)';

    /** The SQL of "the journal `j` sets the books up" (bindings: SET_UP_BINDINGS). */
    private const string SET_UP = '(j.kind = ? or j.source_type in (?, ?) or exists (select 1 from journals oj where oj.id = j.reverses_journal_id and oj.school_id = j.school_id and oj.kind = ?))';

    /**
     * The lines not on a money account of the counted journals dated $from to $to, summed per account, by code.
     *
     * @return list<CashFlowLine>
     */
    public static function nonMoneyLines(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = self::counted($from, $to)
            ->whereNull('a.money_kind')
            ->groupBy('a.id', 'a.school_id', 'a.code', 'a.name', 'a.cash_flow_activity')
            ->orderBy('a.code')
            ->selectRaw("a.id::text as account_id, a.name, a.cash_flow_activity, sum(l.debit_amount)::bigint as debit, sum(l.credit_amount)::bigint as credit,
                coalesce((select string_agg(m.mapping_key, ',' order by m.mapping_key) from ledger_account_mappings m where m.account_id = a.id and m.school_id = a.school_id), '') as mapping_keys")
            ->get();

        $lines = [];
        foreach ($rows as $row) {
            $activity = $row->cash_flow_activity ?? null;
            $debit = $row->debit ?? null;
            $credit = $row->credit ?? null;
            if (! is_string($row->account_id ?? null) || ! is_string($row->name ?? null) || ! is_string($row->mapping_keys ?? null) || ($activity !== null && ! is_string($activity)) || ! is_int($debit) || ! is_int($credit)) {
                throw new LogicException('A cash flow line came back in another shape.');
            }
            $lines[] = [
                'account_id' => $row->account_id,
                'mapping_keys' => $row->mapping_keys === '' ? [] : explode(',', $row->mapping_keys),
                'name' => $row->name,
                'activity' => $activity === null ? null : CashFlowActivity::from($activity),
                'debit' => Money::chhetrum($debit),
                'credit' => Money::chhetrum($credit),
            ];
        }

        return $lines;
    }

    /** The money accounts' net movement (debits less credits) on the counted journals dated $from to $to. */
    public static function moneyChange(CarbonImmutable $from, CarbonImmutable $to): Money
    {
        return self::net(self::counted($from, $to)->whereNotNull('a.money_kind'));
    }

    /** The money accounts' balance (debits less credits) on every journal dated $asOf or before. */
    public static function balance(CarbonImmutable $asOf): Money
    {
        return self::net(self::lines()->whereNotNull('a.money_kind')->where('j.entry_date', '<=', $asOf->toDateString()));
    }

    /** The money accounts' net movement on the journals dated $from to $to that set the books up (left out of the sections). */
    public static function setUpMoney(CarbonImmutable $from, CarbonImmutable $to): Money
    {
        return self::net(self::lines()
            ->whereNotNull('a.money_kind')
            ->whereBetween('j.entry_date', [$from->toDateString(), $to->toDateString()])
            ->whereRaw(self::SET_UP, self::setUpBindings()));
    }

    /** The lines of the counted journals dated $from to $to. */
    private static function counted(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return self::lines()
            ->whereBetween('j.entry_date', [$from->toDateString(), $to->toDateString()])
            ->whereRaw(self::HAS_MONEY)
            ->whereRaw('not '.self::SET_UP, self::setUpBindings());
    }

    /** @return list<string> */
    private static function setUpBindings(): array
    {
        return [JournalKind::Opening->value, OutstandingItem::SOURCE_TYPE, OutstandingList::SOURCE_TYPE, JournalKind::Opening->value];
    }

    private static function lines(): Builder
    {
        return DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->join('ledger_accounts as a', fn (JoinClause $join) => $join->on('a.id', '=', 'l.account_id')->on('a.school_id', '=', 'l.school_id'));
    }

    private static function net(Builder $query): Money
    {
        $net = $query->selectRaw('coalesce(sum(l.debit_amount - l.credit_amount), 0)::bigint as net')->value('net');

        return is_int($net) ? Money::chhetrum($net) : throw new LogicException('A money total came back in another shape.');
    }
}

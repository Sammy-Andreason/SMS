<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Calculation\NormalSide;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningEntry;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Platform\Money\Money;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The reads of the opening balances (design 3.16; plan L4, M11), of the current school (row-level security keeps
 * them to it): the figures typed, what the system holds from its opening journals, what is left on Opening balance
 * equity, and the opening journal in force; and the one lock that posting and reversing it take.
 */
final class OpeningReads
{
    /** The mapping key of Opening balance equity (3900). */
    public const string OPENING_EQUITY = 'ledger.opening_equity';

    /**
     * The school's opening lock until the transaction ends (a transaction-scoped advisory lock): the opening entries
     * are insert-only, so cannot be locked FOR UPDATE. PostOpeningJournal and ReverseJournal (of the opening journal)
     * take it first, so two posts never both find none in force, and a reversal never crosses a post.
     */
    public static function lock(string $schoolId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['ledger_opening:'.$schoolId]);
    }

    /**
     * The figures typed, by account id, in account code order.
     *
     * @return array<string, array{debit: Money, credit: Money}>
     */
    public static function figures(): array
    {
        $figures = [];
        foreach (OpeningFigure::query()->join('ledger_accounts as a', 'a.id', '=', 'ledger_opening_figures.account_id')->orderBy('a.code')
            ->get(['ledger_opening_figures.account_id', 'ledger_opening_figures.debit_amount', 'ledger_opening_figures.credit_amount']) as $figure) {
            $figures[$figure->account_id] = ['debit' => $figure->debit_amount, 'credit' => $figure->credit_amount];
        }

        return $figures;
    }

    /**
     * The figures typed for every account typed or held in $system (nothing for one not typed), with whether it is a
     * control account, in account code order: what OpeningCheck::rows() takes. Opening balance equity is left out, as
     * system() leaves it out.
     *
     * @param  array<string, array{debit: Money, credit: Money}>  $system
     * @return array<string, array{debit: Money, credit: Money, is_control: bool}>
     */
    public static function typed(array $system): array
    {
        $figures = self::figures();
        $typed = [];
        $accounts = LedgerAccount::query()->whereKey([...array_keys($figures), ...array_keys($system)])
            ->whereNotIn('id', AccountMapping::query()->where('mapping_key', self::OPENING_EQUITY)->select('account_id'));
        foreach ($accounts->orderBy('code')->get(['id', 'is_control']) as $account) {
            $typed[$account->id] = [...$figures[$account->id] ?? ['debit' => Money::zero(), 'credit' => Money::zero()], 'is_control' => $account->is_control];
        }

        return $typed;
    }

    /**
     * What the system holds of the opening balances, by account: the debits and credits of every opening journal (the
     * ledger's own, and Fees' and Payables' opening documents), of every reversal of one, and of any other journal
     * with a line on Opening balance equity (an opening charge's cancellation, fees plan C15 carry), of every date;
     * Opening balance equity itself left out (what is left on it is openingEquity()). One grouped query.
     *
     * @return array<string, array{debit: Money, credit: Money}>
     */
    public static function system(): array
    {
        $rows = DB::select(<<<'SQL'
            select l.account_id::text as account_id, sum(l.debit_amount)::bigint as debit, sum(l.credit_amount)::bigint as credit
            from journal_lines l
            join journals j on j.id = l.journal_id and j.school_id = l.school_id
            left join journals o on o.id = j.reverses_journal_id and o.school_id = j.school_id
            where (j.kind = 'opening'
               or (j.kind = 'reversal' and o.kind = 'opening')
               or exists (
                   select 1 from journal_lines e
                   join ledger_account_mappings m on m.account_id = e.account_id and m.school_id = e.school_id and m.mapping_key = ?
                   where e.journal_id = j.id and e.school_id = j.school_id
               ))
              and not exists (select 1 from ledger_account_mappings x where x.account_id = l.account_id and x.school_id = l.school_id and x.mapping_key = ?)
            group by l.account_id
            SQL, [self::OPENING_EQUITY, self::OPENING_EQUITY]);

        $system = [];
        foreach ($rows as $row) {
            if (! is_object($row) || ! is_string($row->account_id ?? null)) {
                throw new LogicException('An opening balance row came back in another shape.');
            }
            $system[$row->account_id] = ['debit' => self::money($row, 'debit'), 'credit' => self::money($row, 'credit')];
        }

        return $system;
    }

    /** The balance of Opening balance equity over every date, credit less debit (its normal side); nothing without the mapping. */
    public static function openingEquity(): Money
    {
        $row = DB::selectOne(<<<'SQL'
            select coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit
            from journal_lines l
            join ledger_account_mappings m on m.account_id = l.account_id and m.school_id = l.school_id and m.mapping_key = ?
            SQL, [self::OPENING_EQUITY]);

        return NormalSide::net(AccountType::Equity, self::money($row, 'debit'), self::money($row, 'credit'));
    }

    /**
     * The opening journal in force: the latest posting of it whose journal is not reversed (at most one is, as
     * PostOpeningJournal refuses a second); null when none is.
     *
     * @return array{entry_id: string, journal_id: string, journal_no: string}|null
     */
    public static function inForce(): ?array
    {
        $row = DB::selectOne(<<<'SQL'
            select e.id::text as entry_id, j.id::text as journal_id, j.journal_no
            from ledger_opening_entries e
            join journals j on j.school_id = e.school_id and j.source_type = ? and j.source_id = e.id and j.source_event = ?
            where not exists (select 1 from journals r where r.reverses_journal_id = j.id and r.school_id = j.school_id)
            order by e.posted_at desc, e.id desc
            limit 1
            SQL, [OpeningEntry::SOURCE_TYPE, OpeningEntry::EVENT]);
        if ($row === null) {
            return null;
        }
        if (! is_object($row) || ! is_string($row->entry_id ?? null) || ! is_string($row->journal_id ?? null) || ! is_string($row->journal_no ?? null)) {
            throw new LogicException('The opening journal in force came back in another shape.');
        }

        return ['entry_id' => $row->entry_id, 'journal_id' => $row->journal_id, 'journal_no' => $row->journal_no];
    }

    /** A bigint column of a row as Money; anything else is a driver surprise. */
    private static function money(mixed $row, string $column): Money
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_int($value) ? Money::chhetrum($value) : throw new LogicException("{$column} came back as no integer.");
    }
}

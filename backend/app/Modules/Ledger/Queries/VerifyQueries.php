<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The reads of ledger:verify (LedgerVerifier), over the current school's books (row-level security keeps them to
 * it), each the rows that break one rule; none when the books are right. With $periodId, only the journals of that
 * month (and, for the numbering, its financial year). sum(bigint) is numeric in PostgreSQL, so sums are cast back.
 */
final class VerifyQueries
{
    /** The counter the Poster numbers journals from, per financial year (scope: the year's name). */
    private const string JOURNAL_COUNTER = 'journal';

    /**
     * Journals whose lines do not balance or do not add up to the journal's total, or that have fewer than two lines.
     *
     * @return list<array{journal: string, lines: int, debit: int, credit: int, total: int}>
     */
    public static function unbalancedJournals(?string $periodId): array
    {
        return self::rows('
            select j.journal_no as journal, count(l.id)::int as lines, coalesce(sum(l.debit_amount), 0)::bigint as debit,
                coalesce(sum(l.credit_amount), 0)::bigint as credit, j.total_amount as total
            from journals j
            left join journal_lines l on l.journal_id = j.id and l.school_id = j.school_id
            where (?::uuid is null or j.fiscal_period_id = ?::uuid)
            group by j.id
            having count(l.id) < 2 or coalesce(sum(l.debit_amount), 0) <> coalesce(sum(l.credit_amount), 0)
                or coalesce(sum(l.debit_amount), 0) <> j.total_amount
            order by j.journal_no', [$periodId, $periodId], fn (object $row): array => ['journal' => self::text($row, 'journal'), 'lines' => self::number($row, 'lines'), 'debit' => self::number($row, 'debit'), 'credit' => self::number($row, 'credit'), 'total' => self::number($row, 'total')]);
    }

    /**
     * Every debit and every credit of the books (of the month's journals, with $periodId).
     *
     * @return array{debit: int, credit: int}
     */
    public static function totals(?string $periodId): array
    {
        return self::rows('
            select coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit
            from journal_lines l
            join journals j on j.id = l.journal_id and j.school_id = l.school_id
            where (?::uuid is null or j.fiscal_period_id = ?::uuid)', [$periodId, $periodId], fn (object $row): array => ['debit' => self::number($row, 'debit'), 'credit' => self::number($row, 'credit')])[0];
    }

    /**
     * Lines on an account that takes no postings (a group) or is archived, or whose party does not fit their account:
     * a party where the account has no party kind, none where it has one, or one of another kind. (The lines trigger
     * refuses each at the insert, and the posted-account guard refuses archiving an account with lines; this finds one
     * that got past them.)
     *
     * @return list<array{journal: string, line: int, account: string}>
     */
    public static function misfitLines(?string $periodId): array
    {
        return self::rows('
            select j.journal_no as journal, l.line_no as line, a.code as account
            from journal_lines l
            join journals j on j.id = l.journal_id and j.school_id = l.school_id
            join ledger_accounts a on a.id = l.account_id and a.school_id = l.school_id
            where (?::uuid is null or j.fiscal_period_id = ?::uuid)
                and (a.is_postable is not true or a.archived_at is not null
                    or (a.party_kind is null and (l.party_kind is not null or l.party_id is not null))
                    or (a.party_kind is not null and (l.party_id is null or l.party_kind is distinct from a.party_kind)))
            order by j.journal_no, l.line_no', [$periodId, $periodId], fn (object $row): array => ['journal' => self::text($row, 'journal'), 'line' => self::number($row, 'line'), 'account' => self::text($row, 'account')]);
    }

    /**
     * Financial years whose journals are not numbered 1, 2, 3 ... up to the last number the journal counter handed out
     * for the year: the Poster stores the counter's number on each journal (journal_seq), taken in the posting's own
     * transaction (a rollback gives it back). A year is right when its numbers are distinct, the lowest is 1, and the
     * highest equals both the count of its journals and the counter's last number. Read from the numbers, not the
     * formatted journal_no, whose pattern the school may change.
     *
     * @return list<array{year: string, journals: int, numbered: int, lowest: int, highest: int}>
     */
    public static function numberingGaps(?string $periodId): array
    {
        return self::rows('
            select y.name as year, count(j.id)::int as journals, coalesce(max(c.next_value) - 1, 0)::bigint as numbered,
                coalesce(min(j.journal_seq), 0)::int as lowest, coalesce(max(j.journal_seq), 0)::int as highest
            from fiscal_years y
            left join journals j on j.fiscal_year_id = y.id and j.school_id = y.school_id
            left join document_counters c on c.school_id = y.school_id and c.counter_key = ? and c.scope = y.name
            where (?::uuid is null or y.id = (select p.fiscal_year_id from fiscal_periods p where p.id = ?::uuid))
            group by y.id, y.name
            having count(j.id) <> coalesce(max(c.next_value) - 1, 0)
                or count(distinct j.journal_seq) <> count(j.id)
                or (count(j.id) > 0 and (min(j.journal_seq) <> 1 or max(j.journal_seq) <> count(j.id)))
            order by y.name', [self::JOURNAL_COUNTER, $periodId, $periodId], fn (object $row): array => ['year' => self::text($row, 'year'), 'journals' => self::number($row, 'journals'), 'numbered' => self::number($row, 'numbered'), 'lowest' => self::number($row, 'lowest'), 'highest' => self::number($row, 'highest')]);
    }

    /**
     * Journals posted while their month was closed: by the month's close and reopen events (kept to the microsecond,
     * as posted_at is), the last event before the posting is a close. An event at the very instant of the posting
     * counts as before it only when it is a reopen (a posting that went through found its month open; a close at
     * that instant waited for it). Events of one instant are ordered reopen first, then by id (UUIDv7, in time order).
     *
     * @return list<array{journal: string}>
     */
    public static function postedWhileClosed(?string $periodId): array
    {
        return self::rows("
            select j.journal_no as journal
            from journals j
            where (?::uuid is null or j.fiscal_period_id = ?::uuid)
                and (select e.action from ledger_period_events e
                    where e.school_id = j.school_id and e.fiscal_period_id = j.fiscal_period_id
                        and (e.at < j.posted_at or (e.at = j.posted_at and e.action = 'reopened'))
                    order by e.at desc, (e.action = 'reopened') desc, e.id desc limit 1) = 'closed'
            order by j.journal_no", [$periodId, $periodId], fn (object $row): array => ['journal' => self::text($row, 'journal')]);
    }

    /**
     * Reversals that do not mirror the journal they reverse (same accounts, parties and amounts, sides swapped, same
     * total), or that reverse a reversal (the Poster refuses both; design 3.14).
     *
     * @return list<array{journal: string, reverses: string}>
     */
    public static function badReversals(?string $periodId): array
    {
        $mirror = '
            (select l.account_id, l.party_kind, l.party_id, l.debit_amount, l.credit_amount from journal_lines l where l.journal_id = %1$s.id and l.school_id = %1$s.school_id)
            except all
            (select l.account_id, l.party_kind, l.party_id, l.credit_amount, l.debit_amount from journal_lines l where l.journal_id = %2$s.id and l.school_id = %2$s.school_id)';

        return self::rows('
            select r.journal_no as journal, o.journal_no as reverses
            from journals r
            join journals o on o.id = r.reverses_journal_id and o.school_id = r.school_id
            where (?::uuid is null or r.fiscal_period_id = ?::uuid)
                and (o.kind = \'reversal\' or r.total_amount <> o.total_amount
                    or exists ('.sprintf($mirror, 'r', 'o').') or exists ('.sprintf($mirror, 'o', 'r').'))
            order by r.journal_no', [$periodId, $periodId], fn (object $row): array => ['journal' => self::text($row, 'journal'), 'reverses' => self::text($row, 'reverses')]);
    }

    /**
     * $sql's rows, each made by $row.
     *
     * @template TRow
     *
     * @param  list<mixed>  $bindings
     * @param  Closure(object): TRow  $row
     * @return list<TRow>
     */
    private static function rows(string $sql, array $bindings, Closure $row): array
    {
        $rows = [];
        foreach (DB::select($sql, $bindings) as $each) {
            // Called as a method: a call through a variable is banned here, with float (floatInMoneyCode).
            $rows[] = $row->__invoke(is_object($each) ? $each : throw new LogicException('ledger:verify read a row that is no object.'));
        }

        return $rows;
    }

    /** A text column of a row; anything else is a driver surprise, not a finding. */
    private static function text(object $row, string $column): string
    {
        $value = $row->{$column} ?? null;

        return is_string($value) ? $value : throw new LogicException("ledger:verify read no text for {$column}.");
    }

    /** An integer column of a row (sums are cast back to bigint); anything else is a driver surprise. */
    private static function number(object $row, string $column): int
    {
        $value = $row->{$column} ?? null;

        return is_int($value) ? $value : throw new LogicException("ledger:verify read no integer for {$column}.");
    }
}

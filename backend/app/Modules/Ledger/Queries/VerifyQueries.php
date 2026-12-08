<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The reads of ledger:verify (LedgerVerifier), over the current school's books (row-level security keeps them to
 * it), each the rows that break one rule, as column => value; none when the books are right. With $periodId, only
 * the journals of that month (and, for the numbering, its financial year): every query reads the one binding as
 * `scope.period_id`. sum(bigint) is numeric in PostgreSQL, so sums are cast back.
 */
final class VerifyQueries
{
    /** The counter the Poster numbers journals from, per financial year (scope: the year's name). */
    private const string JOURNAL_COUNTER = 'journal';

    /** The month a run is limited to, or null: `scope.period_id`, joined by every query. */
    private const string SCOPE = 'with scope as (select ?::uuid as period_id) ';

    /**
     * A journal `j` inside the run's month: with one, `j.fiscal_period_id` compared to it alone, so a month's run (the
     * close's checklist, inside its lock) reads that month through the period index; with none, every journal (phase E
     * review I6 e: the one `is null or` form could use no index).
     */
    private static function inScope(?string $periodId): string
    {
        return $periodId === null ? 'true' : 'j.fiscal_period_id = scope.period_id';
    }

    /**
     * Journals whose lines do not balance or do not add up to the journal's total, or that have fewer than two lines.
     *
     * @return list<array<string, int|string>> journal, lines, debit, credit, total
     */
    public static function unbalancedJournals(?string $periodId): array
    {
        return self::rows('
            select j.journal_no as journal, count(l.id)::int as lines, coalesce(sum(l.debit_amount), 0)::bigint as debit,
                coalesce(sum(l.credit_amount), 0)::bigint as credit, j.total_amount as total
            from scope, journals j
            left join journal_lines l on l.journal_id = j.id and l.school_id = j.school_id
            where '.self::inScope($periodId).'
            group by j.id
            having count(l.id) < 2 or coalesce(sum(l.debit_amount), 0) <> coalesce(sum(l.credit_amount), 0)
                or coalesce(sum(l.debit_amount), 0) <> j.total_amount
            order by j.journal_no', $periodId, ['lines', 'debit', 'credit', 'total']);
    }

    /**
     * Every debit and every credit of the books (of the month's journals, with $periodId).
     *
     * @return array<string, int|string> debit, credit
     */
    public static function totals(?string $periodId): array
    {
        return self::rows('
            select coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit
            from scope, journal_lines l
            join journals j on j.id = l.journal_id and j.school_id = l.school_id
            where '.self::inScope($periodId), $periodId, ['debit', 'credit'])[0] ?? throw new LogicException('ledger:verify read no totals.');
    }

    /**
     * Lines on an account that takes no postings (a group) or is archived, or whose party does not fit their account:
     * a party where the account has no party kind, none where it has one, or one of another kind. (The lines trigger
     * refuses each at the insert, and the posted-account guard refuses archiving an account with lines; this finds one
     * that got past them.)
     *
     * @return list<array<string, int|string>> journal, line, account
     */
    public static function misfitLines(?string $periodId): array
    {
        return self::rows('
            select j.journal_no as journal, l.line_no as line, a.code as account
            from scope, journal_lines l
            join journals j on j.id = l.journal_id and j.school_id = l.school_id
            join ledger_accounts a on a.id = l.account_id and a.school_id = l.school_id
            where '.self::inScope($periodId).'
                and (a.is_postable is not true or a.archived_at is not null
                    or (a.party_kind is null and (l.party_kind is not null or l.party_id is not null))
                    or (a.party_kind is not null and (l.party_id is null or l.party_kind is distinct from a.party_kind)))
            order by j.journal_no, l.line_no', $periodId, ['line']);
    }

    /**
     * Financial years whose journals are not numbered 1, 2, 3 ... up to the last number the journal counter handed out
     * for the year: the Poster stores the counter's number on each journal (journal_seq), taken in the posting's own
     * transaction (a rollback gives it back). A year is right when its numbers are distinct, the lowest is 1, and the
     * highest equals both the count of its journals and the counter's last number. Read from the numbers, not the
     * formatted journal_no, whose pattern the school may change.
     *
     * @return list<array<string, int|string>> year, journals, numbered, lowest, highest
     */
    public static function numberingGaps(?string $periodId): array
    {
        return self::rows("
            select y.name as year, count(j.id)::int as journals, coalesce(max(c.next_value) - 1, 0)::bigint as numbered,
                coalesce(min(j.journal_seq), 0)::int as lowest, coalesce(max(j.journal_seq), 0)::int as highest
            from scope, fiscal_years y
            left join journals j on j.fiscal_year_id = y.id and j.school_id = y.school_id
            left join document_counters c on c.school_id = y.school_id and c.counter_key = '".self::JOURNAL_COUNTER."' and c.scope = y.name
            where scope.period_id is null or y.id = (select p.fiscal_year_id from fiscal_periods p where p.id = scope.period_id)
            group by y.id, y.name
            having count(j.id) <> coalesce(max(c.next_value) - 1, 0)
                or count(distinct j.journal_seq) <> count(j.id)
                or (count(j.id) > 0 and (min(j.journal_seq) <> 1 or max(j.journal_seq) <> count(j.id)))
            order by y.name", $periodId, ['journals', 'numbered', 'lowest', 'highest']);
    }

    /**
     * Journals posted while their month was closed: by the month's close and reopen events (kept to the microsecond,
     * as posted_at is), the last event before the posting is a close. An event at the very instant of the posting
     * counts as before it only when it is a reopen (a posting that went through found its month open; a close at
     * that instant waited for it). Events are ordered by time, then, at the posting's own instant only, reopen first,
     * then by id (UUIDv7, in time order): of a reopen and a close at one earlier instant, the later by id stands.
     *
     * @return list<array<string, int|string>> journal
     */
    public static function postedWhileClosed(?string $periodId): array
    {
        return self::rows('
            select j.journal_no as journal
            from scope, journals j
            where '.self::inScope($periodId)."
                and (select e.action from ledger_period_events e
                    where e.school_id = j.school_id and e.fiscal_period_id = j.fiscal_period_id
                        and (e.at < j.posted_at or (e.at = j.posted_at and e.action = 'reopened'))
                    order by e.at desc, (e.at = j.posted_at and e.action = 'reopened') desc, e.id desc limit 1) = 'closed'
            order by j.journal_no", $periodId);
    }

    /**
     * Journals whose entry date lies outside their month, or whose month is of another financial year than theirs
     * (the journals trigger refuses both at the insert; this finds one that got past it).
     *
     * @return list<array<string, int|string>> journal, date (Y-m-d), month (its first day, Y-m-d)
     */
    public static function misdatedJournals(?string $periodId): array
    {
        return self::rows("
            select j.journal_no as journal, to_char(j.entry_date, 'YYYY-MM-DD') as date, to_char(p.starts_on, 'YYYY-MM-DD') as month
            from scope, journals j
            join fiscal_periods p on p.id = j.fiscal_period_id and p.school_id = j.school_id
            where ".self::inScope($periodId).'
                and (j.entry_date < p.starts_on or j.entry_date > p.ends_on or p.fiscal_year_id <> j.fiscal_year_id)
            order by j.journal_no', $periodId);
    }

    /**
     * Lines on accumulated surplus (the account with JournalTriggers::ACCUMULATED_SURPLUS) whose journal is neither an
     * opening one nor the reversal of one (N11). The Poster and the lines trigger refuse each; this finds one that got
     * past them.
     *
     * @return list<array<string, int|string>> journal, line
     */
    public static function surplusOutsideOpening(?string $periodId): array
    {
        return self::rows('
            select j.journal_no as journal, l.line_no as line
            from scope, journal_lines l
            join journals j on j.id = l.journal_id and j.school_id = l.school_id
            join ledger_accounts a on a.id = l.account_id and a.school_id = l.school_id
            left join journals o on o.id = j.reverses_journal_id and o.school_id = j.school_id
            where '.self::inScope($periodId)."
                and a.system_key = ?
                and not (j.kind = 'opening' or (j.kind = 'reversal' and o.kind is not distinct from 'opening'))
            order by j.journal_no, l.line_no", $periodId, ['line'], [JournalTriggers::ACCUMULATED_SURPLUS]);
    }

    /**
     * Journals dated before the school's switch-over date $switchOver (Y-m-d; design 5.4, D19), or any journal when
     * it has none (Books setup not complete). The Poster refuses both; this finds one that got past it.
     *
     * @return list<array<string, int|string>> journal, date (Y-m-d)
     */
    public static function beforeSwitchOver(?string $periodId, ?string $switchOver): array
    {
        return self::rows("
            select j.journal_no as journal, to_char(j.entry_date, 'YYYY-MM-DD') as date
            from scope, journals j
            where ".self::inScope($periodId)."
                and j.entry_date < coalesce(?::date, 'infinity'::date)
            order by j.journal_no", $periodId, bindings: [$switchOver]);
    }

    /**
     * Reversals that do not mirror the journal they reverse (same accounts, parties and amounts, sides swapped, same
     * total), or that reverse a reversal (the Poster refuses both; design 3.14).
     *
     * @return list<array<string, int|string>> journal, reverses
     */
    public static function badReversals(?string $periodId): array
    {
        $mirror = '
            (select l.account_id, l.party_kind, l.party_id, l.debit_amount, l.credit_amount from journal_lines l where l.journal_id = %1$s.id and l.school_id = %1$s.school_id)
            except all
            (select l.account_id, l.party_kind, l.party_id, l.credit_amount, l.debit_amount from journal_lines l where l.journal_id = %2$s.id and l.school_id = %2$s.school_id)';

        return self::rows('
            select j.journal_no as journal, o.journal_no as reverses
            from scope, journals j
            join journals o on o.id = j.reverses_journal_id and o.school_id = j.school_id
            where '.self::inScope($periodId)."
                and (o.kind = 'reversal' or j.total_amount <> o.total_amount
                    or exists (".sprintf($mirror, 'j', 'o').') or exists ('.sprintf($mirror, 'o', 'j').'))
            order by j.journal_no', $periodId);
    }

    /**
     * $sql's rows (the scope binding first, then $bindings) as column => value: each of $numbers an integer, every other column a text.
     * Anything else (a row that is no object, a numeric that came back as text) is a driver surprise, not a finding.
     *
     * @param  list<string>  $numbers  the integer columns
     * @param  list<string|null>  $bindings  the query's own bindings, after the scope's
     * @return list<array<string, int|string>>
     */
    private static function rows(string $sql, ?string $periodId, array $numbers = [], array $bindings = []): array
    {
        $rows = [];
        foreach (DB::select(self::SCOPE.$sql, [$periodId, ...$bindings]) as $row) {
            $typed = [];
            foreach (is_object($row) ? get_object_vars($row) : throw new LogicException('ledger:verify read a row that is no object.') as $column => $value) {
                $number = in_array($column, $numbers, true);
                $typed[(string) $column] = ($number ? is_int($value) : is_string($value))
                    ? $value
                    : throw new LogicException('ledger:verify read no '.($number ? 'integer' : 'text')." for {$column}.");
            }
            $rows[] = $typed;
        }

        return $rows;
    }
}

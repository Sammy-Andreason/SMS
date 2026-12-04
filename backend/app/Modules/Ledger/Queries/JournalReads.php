<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use LogicException;

/**
 * Reads of the current school's journals for the journals screen and the journal register (design 7.2, 8.1); row-level
 * security keeps them to the school. Read only and lock free.
 */
final class JournalReads
{
    /** The journal counter (LedgerPoster numbers each journal from it, scoped by the financial year's name). */
    private const string JOURNAL_COUNTER = 'journal';

    /**
     * The source types the school's journals have, in order.
     *
     * @return list<string>
     */
    public static function sourceTypes(): array
    {
        $types = [];
        foreach (DB::table('journals')->distinct()->orderBy('source_type')->pluck('source_type') as $type) {
            $types[] = is_string($type) ? $type : throw new LogicException('A source type came back as no text.');
        }

        return $types;
    }

    /**
     * The school's financial years by name, oldest first.
     *
     * @return list<string>
     */
    public static function years(): array
    {
        $years = [];
        foreach (DB::table('fiscal_years')->orderBy('starts_on')->pluck('name') as $name) {
            $years[] = is_string($name) ? $name : throw new LogicException('A year name came back as no text.');
        }

        return $years;
    }

    /**
     * The financial year $year's numbering: how many numbers the journal counter handed out (`issued`), how many
     * journals the year holds (`listed`), and how many of the numbers 1 to `issued` no journal carries (`missing`).
     *
     * @return array{issued: int, listed: int, missing: int}
     */
    public static function registerCounts(string $year): array
    {
        $row = DB::selectOne("
            with y as (select id, name from fiscal_years where name = ?),
                c as (select coalesce(max(next_value) - 1, 0)::int as issued from document_counters, y where counter_key = '".self::JOURNAL_COUNTER."' and scope = y.name)
            select c.issued,
                (select count(*)::int from journals j, y where j.fiscal_year_id = y.id) as listed,
                (select count(*)::int from generate_series(1, c.issued) s(n)
                    where not exists (select 1 from journals j, y where j.fiscal_year_id = y.id and j.journal_seq = s.n)) as missing
            from c", [$year]);

        return ['issued' => self::count($row, 'issued'), 'listed' => self::count($row, 'listed'), 'missing' => self::count($row, 'missing')];
    }

    private static function count(mixed $row, string $column): int
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_int($value) ? $value : throw new LogicException("The register's {$column} came back as no integer.");
    }

    /**
     * Every number 1 to the last the counter handed out for $year, in order, each with its journal (none when it is
     * missing; a number is a journal's once only, by the unique index). Read a page at a time.
     *
     * @return LazyCollection<int, object{sequence: int|null, journal_no: string|null, entry_date: string|null, kind: string|null, source_type: string|null, description: string|null, total_amount: int|null}>
     */
    public static function register(string $year, int $issued): LazyCollection
    {
        $journals = DB::table('journals as j')
            ->join('fiscal_years as y', fn (JoinClause $join) => $join->on('y.id', '=', 'j.fiscal_year_id')->on('y.school_id', '=', 'j.school_id'))
            ->where('y.name', $year)
            ->select('j.*');

        /** @var LazyCollection<int, object{sequence: int|null, journal_no: string|null, entry_date: string|null, kind: string|null, source_type: string|null, description: string|null, total_amount: int|null}> */
        return DB::query()
            ->fromRaw('generate_series(1, ?::int) as s(n)', [$issued])
            ->leftJoinSub($journals, 'j', 'j.journal_seq', '=', 's.n')
            ->selectRaw('s.n::int as sequence, j.journal_no, j.entry_date::text as entry_date, j.kind, j.source_type, j.description, j.total_amount')
            ->orderBy('s.n')
            ->lazy(1000);
    }
}

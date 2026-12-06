<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Contracts\PartyKind;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Reads of the posted journals and lines of the current school (row-level security keeps them to it). */
final class BalanceQueries
{
    /**
     * The debits and the credits of $partyId's lines on $accountId, from journals dated $asOf or before (all, when
     * null). sum(bigint) is numeric in PostgreSQL, so it is cast back to bigint.
     *
     * @return array{debit: Money, credit: Money}
     */
    public static function partyTotals(string $accountId, PartyKind $kind, string $partyId, ?CarbonImmutable $asOf): array
    {
        $row = DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->where('l.account_id', $accountId)
            ->where('l.party_kind', $kind->value)
            ->where('l.party_id', $partyId)
            ->when($asOf !== null, fn (Builder $query) => $query->where('j.entry_date', '<=', $asOf?->toDateString()))
            ->selectRaw('coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit')
            ->first();

        return ['debit' => self::chhetrum($row, 'debit'), 'credit' => self::chhetrum($row, 'credit')];
    }

    /**
     * The debits and the credits of every party of $kind on $accountId, from journals dated $asOf or before (all,
     * when null), by party id.
     *
     * @return array<string, array{debit: Money, credit: Money}>
     */
    public static function partiesTotals(string $accountId, PartyKind $kind, ?CarbonImmutable $asOf): array
    {
        $rows = DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->where('l.account_id', $accountId)
            ->where('l.party_kind', $kind->value)
            ->whereNotNull('l.party_id')
            ->when($asOf !== null, fn (Builder $query) => $query->where('j.entry_date', '<=', $asOf?->toDateString()))
            ->groupBy('l.party_id')
            ->selectRaw('l.party_id::text as party_id, coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $party = is_string($row->party_id ?? null) ? $row->party_id : throw new LogicException('A party id came back as no text.');
            $totals[$party] = ['debit' => self::chhetrum($row, 'debit'), 'credit' => self::chhetrum($row, 'credit')];
        }

        return $totals;
    }

    /**
     * The debits and the credits of every line on $accountId from journals dated $from to $to, both included and either
     * open when null (all journals to $to: a balance), of $sourceTypes' journals only when given (AccountTotals).
     *
     * @param  list<string>|null  $sourceTypes
     * @return array{debit: Money, credit: Money}
     */
    public static function accountTotals(string $accountId, ?CarbonImmutable $from, ?CarbonImmutable $to, ?array $sourceTypes = null): array
    {
        $row = DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->where('l.account_id', $accountId)
            ->when($from !== null, fn (Builder $query) => $query->where('j.entry_date', '>=', $from?->toDateString()))
            ->when($to !== null, fn (Builder $query) => $query->where('j.entry_date', '<=', $to?->toDateString()))
            ->when($sourceTypes !== null, fn (Builder $query) => $query->whereIn('j.source_type', $sourceTypes ?? []))
            ->selectRaw('coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit')
            ->first();

        return ['debit' => self::chhetrum($row, 'debit'), 'credit' => self::chhetrum($row, 'credit')];
    }

    /**
     * The debits of the lines on each of $accountIds from journals dated $from to $to, both included, of $sourceTypes'
     * journals only when given, by account id, in one grouped read (an account with none is left out).
     *
     * @param  list<string>  $accountIds
     * @param  list<string>|null  $sourceTypes
     * @return array<string, Money>
     */
    public static function debitsByAccount(array $accountIds, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes = null): array
    {
        if ($accountIds === []) {
            return [];
        }
        $rows = DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->whereIn('l.account_id', $accountIds)
            ->whereBetween('j.entry_date', [$from->toDateString(), $to->toDateString()])
            ->when($sourceTypes !== null, fn (Builder $query) => $query->whereIn('j.source_type', $sourceTypes ?? []))
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id::text as account_id, coalesce(sum(l.debit_amount), 0)::bigint as debit')
            ->get();

        $debits = [];
        foreach ($rows as $row) {
            $debits[is_string($row->account_id ?? null) ? $row->account_id : throw new LogicException('An account came back as no text.')] = self::chhetrum($row, 'debit');
        }

        return $debits;
    }

    /**
     * The debits and the credits of $accountId's lines per entry date from $from to $to (both included; no upper bound
     * when null), ascending: AccountTotals::dailyMovements().
     *
     * @return array<string, array{debit: Money, credit: Money}>
     */
    public static function dailyTotals(string $accountId, CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $rows = DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->where('l.account_id', $accountId)
            ->where('j.entry_date', '>=', $from->toDateString())
            ->when($to !== null, fn (Builder $query) => $query->where('j.entry_date', '<=', $to?->toDateString()))
            ->groupBy('j.entry_date')
            ->orderBy('j.entry_date')
            ->selectRaw('j.entry_date::text as day, coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit')
            ->get();

        $days = [];
        foreach ($rows as $row) {
            $day = is_string($row->day ?? null) ? $row->day : throw new LogicException('A day came back as no text.');
            $days[$day] = ['debit' => self::chhetrum($row, 'debit'), 'credit' => self::chhetrum($row, 'credit')];
        }

        return $days;
    }

    /**
     * The journals of $sourceType per source id and event (SourceJournals).
     *
     * @return array<string, array<string, int>>
     */
    public static function sourceCounts(string $sourceType): array
    {
        $counts = [];
        foreach (DB::select('select source_id::text as source_id, source_event, count(*)::int as journals from journals where source_type = ? group by source_id, source_event', [$sourceType]) as $row) {
            if (! is_object($row) || ! is_string($row->source_id ?? null) || ! is_string($row->source_event ?? null) || ! is_int($row->journals ?? null)) {
                throw new LogicException('A source count came back in another shape.');
            }
            $counts[$row->source_id][$row->source_event] = $row->journals;
        }

        return $counts;
    }

    /**
     * The entry date of each of $sourceIds' journal of $sourceType and $sourceEvent (SourceJournals::entryDates()).
     *
     * @param  list<string>  $sourceIds  uuids
     * @return array<string, CarbonImmutable>
     */
    public static function sourceDates(string $sourceType, array $sourceIds, string $sourceEvent): array
    {
        if ($sourceIds === []) {
            return [];
        }
        $dates = [];
        foreach (DB::table('journals')->where('source_type', $sourceType)->where('source_event', $sourceEvent)->whereIn('source_id', $sourceIds)
            ->selectRaw('source_id::text as source_id, entry_date::text as entry_date')->get() as $row) {
            if (! is_string($row->source_id ?? null) || ! is_string($row->entry_date ?? null)) {
                throw new LogicException('A source date came back in another shape.');
            }
            $dates[$row->source_id] = CarbonImmutable::parse($row->entry_date);
        }

        return $dates;
    }

    /** A bigint column of an aggregate row (one always comes back), as Money; anything else is a driver surprise. */
    private static function chhetrum(mixed $row, string $column): Money
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_int($value) ? Money::chhetrum($value) : throw new LogicException("The sum of {$column} came back as no integer.");
    }
}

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

/** Sums over the posted lines of the current school (row-level security keeps them to it). */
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

    /** A bigint column of an aggregate row (one always comes back), as Money; anything else is a driver surprise. */
    private static function chhetrum(mixed $row, string $column): Money
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_int($value) ? Money::chhetrum($value) : throw new LogicException("The sum of {$column} came back as no integer.");
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Calculation\NormalSide;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The reads of the trial balance and the general ledger (design 7.2, 8.1): live grouped queries over the posted
 * lines of the current school (row-level security keeps them to it), no stored balances (ARCHITECTURE 4.5). Read
 * only and lock free, so a report may run them in its read-only snapshot.
 */
final class BalanceReads
{
    /**
     * Each account with lines in the range, by code: its balance on the side it stands (a debit balance in `debit`,
     * a credit one in `credit`, the other zero). $from null: as of $to, every journal dated $to or before; else the
     * movement of the journals dated $from to $to. An account whose lines net to nothing is left out. One grouped
     * query.
     *
     * @return list<array{account_id: string, code: string, name: string, type: AccountType, debit: Money, credit: Money}>
     */
    public static function trialBalance(?CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = self::lines()
            ->join('ledger_accounts as a', fn (JoinClause $join) => $join->on('a.id', '=', 'l.account_id')->on('a.school_id', '=', 'l.school_id'))
            ->where('j.entry_date', '<=', $to->toDateString())
            ->when($from !== null, fn (Builder $query) => $query->where('j.entry_date', '>=', $from?->toDateString()))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type')
            ->havingRaw('sum(l.debit_amount) <> sum(l.credit_amount)')
            ->orderBy('a.code')
            ->selectRaw('a.id::text as account_id, a.code, a.name, a.type, sum(l.debit_amount)::bigint as debit, sum(l.credit_amount)::bigint as credit')
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            if (! is_string($row->account_id ?? null) || ! is_string($row->code ?? null) || ! is_string($row->name ?? null) || ! is_string($row->type ?? null)) {
                throw new LogicException('A trial balance row came back in another shape.');
            }
            // Debits less credits, as a debit balance (positive) or a credit balance (negative).
            $net = self::money($row, 'debit')->minusAllowingNegative(self::money($row, 'credit'));
            $debit = $net->isPositive();
            $balances[] = [
                'account_id' => $row->account_id,
                'code' => $row->code,
                'name' => $row->name,
                'type' => AccountType::from($row->type),
                'debit' => $debit ? $net : Money::zero(),
                'credit' => $debit ? Money::zero() : Money::zero()->minusAllowingNegative($net),
            ];
        }

        return $balances;
    }

    /**
     * $accountId's general ledger from $from to $to: its opening balance (the lines of journals dated before $from,
     * signed by its normal side) and its lines in the range, in date order, then journal number, then line; only
     * $party's lines, and $party's opening balance, when given. The opening is one grouped query; the lines are
     * read as a stream.
     *
     * @return array{opening: Money, lines: iterable<int, array{journal_id: string, journal_no: string, entry_date: string, description: string, debit: Money, credit: Money, party_id: string|null}>}
     */
    public static function ledger(string $accountId, CarbonImmutable $from, CarbonImmutable $to, ?PartyRef $party = null): array
    {
        $type = LedgerAccount::query()->findOrFail($accountId)->type;
        $opening = self::onAccount($accountId, $party)->where('j.entry_date', '<', $from->toDateString())
            ->selectRaw('coalesce(sum(l.debit_amount), 0)::bigint as debit, coalesce(sum(l.credit_amount), 0)::bigint as credit')
            ->first();

        return [
            'opening' => NormalSide::net($type, self::money($opening, 'debit'), self::money($opening, 'credit')),
            'lines' => self::ledgerLines(self::onAccount($accountId, $party)->whereBetween('j.entry_date', [$from->toDateString(), $to->toDateString()])),
        ];
    }

    /** The lines on $accountId, only $party's when given. */
    private static function onAccount(string $accountId, ?PartyRef $party): Builder
    {
        return self::lines()
            ->where('l.account_id', $accountId)
            ->when($party !== null, fn (Builder $query) => $query->where('l.party_kind', $party?->kind->value)->where('l.party_id', $party?->id));
    }

    /**
     * The balance of each party with lines on the control account $accountId, from journals dated $asOf or before,
     * signed by the account's normal side, by party id; a party whose lines net to nothing is left out. One grouped
     * query.
     *
     * @return array<string, Money>
     */
    public static function parties(string $accountId, CarbonImmutable $asOf): array
    {
        $type = LedgerAccount::query()->findOrFail($accountId)->type;
        $rows = self::lines()
            ->where('l.account_id', $accountId)
            ->whereNotNull('l.party_id')
            ->where('j.entry_date', '<=', $asOf->toDateString())
            ->groupBy('l.party_id')
            ->havingRaw('sum(l.debit_amount) <> sum(l.credit_amount)')
            ->orderBy('l.party_id')
            ->selectRaw('l.party_id::text as party_id, sum(l.debit_amount)::bigint as debit, sum(l.credit_amount)::bigint as credit')
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            $party = is_string($row->party_id ?? null) ? $row->party_id : throw new LogicException('A party id came back as no text.');
            $balances[$party] = NormalSide::net($type, self::money($row, 'debit'), self::money($row, 'credit'));
        }

        return $balances;
    }

    /**
     * @return iterable<int, array{journal_id: string, journal_no: string, entry_date: string, description: string, debit: Money, credit: Money, party_id: string|null}>
     */
    private static function ledgerLines(Builder $query): iterable
    {
        $query->orderBy('j.entry_date')->orderBy('j.journal_seq')->orderBy('j.journal_no')->orderBy('l.line_no')
            ->selectRaw("j.id::text as journal_id, j.journal_no, j.entry_date::text as entry_date, coalesce(nullif(l.memo, ''), j.description) as description,
                l.debit_amount as debit, l.credit_amount as credit, l.party_id::text as party_id");

        // Read a page at a time in that order (journal numbers and line numbers are unique, so the order is total).
        foreach ($query->lazy(1000) as $row) {
            if (! is_string($row->journal_id ?? null) || ! is_string($row->journal_no ?? null) || ! is_string($row->entry_date ?? null) || ! is_string($row->description ?? null)) {
                throw new LogicException('A ledger line came back in another shape.');
            }
            $partyId = $row->party_id ?? null;

            yield [
                'journal_id' => $row->journal_id,
                'journal_no' => $row->journal_no,
                'entry_date' => $row->entry_date,
                'description' => $row->description,
                'debit' => self::money($row, 'debit'),
                'credit' => self::money($row, 'credit'),
                'party_id' => is_string($partyId) ? $partyId : null,
            ];
        }
    }

    /** The posted lines joined to their journals. */
    private static function lines(): Builder
    {
        return DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'));
    }

    /** A bigint column of a row as Money; anything else is a driver surprise. */
    private static function money(mixed $row, string $column): Money
    {
        $value = is_object($row) ? ($row->{$column} ?? null) : null;

        return is_int($value) ? Money::chhetrum($value) : throw new LogicException("{$column} came back as no integer.");
    }
}

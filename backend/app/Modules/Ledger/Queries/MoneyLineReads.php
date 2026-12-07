<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The journal lines on money accounts of the current school (row-level security keeps them to it), for the MoneyLines
 * contract (plan F3a). A line is cancelled when its journal is a reversal or has been reversed (M3); a cancelled line
 * names its partner, the mirror line in the journal on the other side of the reversal, and the reversal's day (F3b).
 */
final class MoneyLineReads
{
    /**
     * The SQL of "the journal `j` is cancelled": a reversal (JournalKind::Reversal, written out so the SQL stays a
     * literal; MoneyLinesTest reads a reversal's lines as cancelled), or reversed.
     */
    private const string CANCELLED = "(j.kind = 'reversal' or exists (select 1 from journals r where r.reverses_journal_id = j.id and r.school_id = j.school_id))";

    /** Whether $accountId is a money account of the school (archived or not). */
    public static function isMoneyAccount(string $accountId): bool
    {
        return DB::table('ledger_accounts')->where('id', $accountId)->whereNotNull('money_kind')->exists();
    }

    /** @return list<MoneyLine> */
    public static function on(string $accountId, ?CarbonImmutable $from, CarbonImmutable $to): array
    {
        return self::read(self::lines()
            ->where('l.account_id', $accountId)
            ->when($from !== null, fn (Builder $query) => $query->where('j.entry_date', '>=', $from?->toDateString()))
            ->where('j.entry_date', '<=', $to->toDateString()));
    }

    /**
     * @param  non-empty-list<string>  $lineIds  uuids
     * @return list<MoneyLine>
     */
    public static function byIds(array $lineIds): array
    {
        return self::read(self::lines()->whereIn('l.id', $lineIds));
    }

    /**
     * The lines with, for a cancelled one, its partner: the journal on the other side of the reversal (`o`, the reversal
     * of a reversed journal or the journal a reversal reverses) and its line of the same number (`p`, the mirror: a
     * reversal writes its original's lines in order).
     */
    private static function lines(): Builder
    {
        return DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->join('ledger_accounts as a', fn (JoinClause $join) => $join->on('a.id', '=', 'l.account_id')->on('a.school_id', '=', 'l.school_id'))
            ->leftJoin('journals as o', fn (JoinClause $join) => $join->on('o.school_id', '=', 'j.school_id')
                ->where(fn (JoinClause $pair) => $pair->whereColumn('o.id', 'j.reverses_journal_id')->orWhereColumn('o.reverses_journal_id', 'j.id')))
            ->leftJoin('journal_lines as p', fn (JoinClause $join) => $join->on('p.journal_id', '=', 'o.id')->on('p.school_id', '=', 'o.school_id')
                ->on('p.line_no', '=', 'l.line_no')->on('p.account_id', '=', 'l.account_id'))
            ->whereNotNull('a.money_kind')
            ->orderBy('j.entry_date')->orderBy('j.posted_at')->orderBy('j.id')->orderBy('l.line_no')
            ->selectRaw('l.id::text as id, l.journal_id::text as journal_id, j.journal_no, j.entry_date::text as entry_date, j.source_type, j.source_id::text as source_id, j.source_event,
                l.debit_amount, l.credit_amount, coalesce(l.memo, j.description) as description, l.account_id::text as account_id,
                j.kind = ? as opening, '.self::CANCELLED.' as cancelled, p.id::text as partner_id,
                (case when j.kind = ? then j.entry_date else o.entry_date end)::text as cancelled_on', [JournalKind::Opening->value, JournalKind::Reversal->value]);
    }

    /** @return list<MoneyLine> */
    private static function read(Builder $query): array
    {
        $lines = [];
        foreach ($query->get() as $row) {
            $debit = (int) self::field($row, 'debit_amount');
            $lines[] = new MoneyLine(
                (string) self::field($row, 'id'),
                (string) self::field($row, 'journal_id'),
                (string) self::field($row, 'journal_no'),
                CarbonImmutable::parse((string) self::field($row, 'entry_date')),
                (string) self::field($row, 'source_type'),
                (string) self::field($row, 'source_id'),
                (string) self::field($row, 'source_event'),
                $debit > 0 ? Side::Debit : Side::Credit,
                Money::chhetrum($debit > 0 ? $debit : (int) self::field($row, 'credit_amount')),
                (string) self::field($row, 'description'),
                (bool) self::field($row, 'cancelled'),
                (bool) self::field($row, 'opening'),
                (string) self::field($row, 'account_id'),
                self::nullable($row, 'partner_id'),
                ($cancelledOn = self::nullable($row, 'cancelled_on')) === null ? null : CarbonImmutable::parse($cancelledOn),
            );
        }

        return $lines;
    }

    private static function nullable(object $row, string $name): ?string
    {
        $value = get_object_vars($row)[$name] ?? null;

        return $value === null || is_string($value) ? $value : throw new LogicException("A money line came back with {$name} that is not text.");
    }

    private static function field(object $row, string $name): string|int|bool
    {
        $value = get_object_vars($row)[$name] ?? null;

        return is_string($value) || is_int($value) || is_bool($value) ? $value : throw new LogicException("A money line came back without {$name}.");
    }
}

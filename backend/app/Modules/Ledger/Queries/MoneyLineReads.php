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
 * contract (plan F3a). A line is cancelled when its journal is a reversal or has been reversed (M3): the same rule
 * MoneyLineTriggers holds a new match to.
 */
final class MoneyLineReads
{
    /**
     * The SQL of "the journal `j` is cancelled": a reversal (JournalKind::Reversal, written out so the SQL stays a
     * literal; MoneyLinesTest reads a reversal's lines as cancelled), or reversed.
     */
    public const string CANCELLED = "(j.kind = 'reversal' or exists (select 1 from journals r where r.reverses_journal_id = j.id and r.school_id = j.school_id))";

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

    private static function lines(): Builder
    {
        return DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'))
            ->join('ledger_accounts as a', fn (JoinClause $join) => $join->on('a.id', '=', 'l.account_id')->on('a.school_id', '=', 'l.school_id'))
            ->whereNotNull('a.money_kind')
            ->orderBy('j.entry_date')->orderBy('j.posted_at')->orderBy('j.id')->orderBy('l.line_no')
            ->selectRaw('l.id::text as id, l.journal_id::text as journal_id, j.journal_no, j.entry_date::text as entry_date, j.source_type, j.source_id::text as source_id, j.source_event,
                l.debit_amount, l.credit_amount, coalesce(l.memo, j.description) as description, l.account_id::text as account_id,
                j.kind = ? as opening, '.self::CANCELLED.' as cancelled', [JournalKind::Opening->value]);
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
            );
        }

        return $lines;
    }

    private static function field(object $row, string $name): string|int|bool
    {
        $value = get_object_vars($row)[$name] ?? null;

        return is_string($value) || is_int($value) || is_bool($value) ? $value : throw new LogicException("A money line came back without {$name}.");
    }
}

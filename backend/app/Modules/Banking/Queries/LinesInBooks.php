<?php

declare(strict_types=1);

namespace App\Modules\Banking\Queries;

use App\Modules\Banking\Models\BankLineSetAside;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Database\IdChunks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one rule of which statement lines are in the books (Phase F review I-2 and I-4), so the reads cannot drift. Two
 * kinds of line are outside them:
 * - a line dated before the books' switch-over date: the opening balance already holds what it moved;
 * - a line set aside (BankLineSetAside, standing): one that should not be there, a line doubled by an overlapping
 *   import.
 * Such a line is never matched (MatchReads' open lines, the matcher, MatchByHand), never counted as unmatched (the
 * counts, the home card, completing a reconciliation, in doubt), never a statement item in the figures
 * (ReconciliationReads), and the Reconcile screen shows it apart. A statement's own opening and closing balances still
 * hold it: they are the bank's figures, so setting a genuine line aside hides nothing: the difference stays. Between
 * statement ends, statementBalance() counts the lines before the switch-over (the bank's movements) but not the lines
 * set aside (notSetAside(): a doubled line moved nothing; re-review minor 1). A bank with a line since the switch-over,
 * set aside or not, has something to reconcile (sinceSwitchOver(); re-review minor 6).
 */
final readonly class LinesInBooks
{
    public function __construct(private BooksSetup $books) {}

    /**
     * Keeps $query (over `bank_statement_lines`, or the alias $table) to the lines in the books.
     *
     * @param  Builder<BankStatementLine>|QueryBuilder  $query
     */
    public function scope(Builder|QueryBuilder $query, string $table = 'bank_statement_lines'): void
    {
        $this->sinceSwitchOver($query, $table);
        self::notSetAside($query, $table);
    }

    /**
     * Keeps $query (over `bank_statement_lines`, or the alias $table) to the lines dated on or after the switch-over,
     * set aside or not: a bank with such a line has something to reconcile (BankingCloseChecks, re-review minor 6).
     *
     * @param  Builder<BankStatementLine>|QueryBuilder  $query
     */
    public function sinceSwitchOver(Builder|QueryBuilder $query, string $table = 'bank_statement_lines'): void
    {
        $switchOver = $this->switchOver();
        if ($switchOver !== null) {
            $query->where($table.'.txn_date', '>=', $switchOver->toDateString());
        }
    }

    /**
     * Keeps $query (over `bank_statement_lines`, or the alias $table) to the lines not set aside, whatever their date:
     * the bank's own movements, as the statement balance counts them (ReconciliationReads::statementBalance(),
     * re-review minor 1).
     *
     * @param  Builder<BankStatementLine>|QueryBuilder  $query
     */
    public static function notSetAside(Builder|QueryBuilder $query, string $table = 'bank_statement_lines'): void
    {
        $query->whereNotExists(fn (QueryBuilder $aside) => $aside->selectRaw('1')->from('bank_line_set_asides as sa')
            ->whereColumn('sa.bank_statement_line_id', $table.'.id')->whereNull('sa.voided_at'));
    }

    /** Whether $line is set aside now (a standing BankLineSetAside). */
    public function setAside(BankStatementLine $line): bool
    {
        return BankLineSetAside::query()->where('bank_statement_line_id', $line->id)->whereNull('voided_at')->exists();
    }

    /**
     * The standing set-asides of $statementLineIds, by line id.
     *
     * @param  list<string>  $statementLineIds
     * @return array<string, BankLineSetAside>
     */
    public function setAsideOf(array $statementLineIds): array
    {
        $found = [];
        foreach (IdChunks::of($statementLineIds) as $chunk) {
            foreach (BankLineSetAside::query()->with('setAsideBy')->whereIn('bank_statement_line_id', $chunk)->whereNull('voided_at')->get() as $aside) {
                $found[$aside->bank_statement_line_id] = $aside;
            }
        }

        return $found;
    }

    /** Whether $line is dated before the books began. */
    public function beforeBooks(BankStatementLine $line): bool
    {
        return self::before($line, $this->switchOver());
    }

    /** Whether $line is dated before $switchOver (switchOver(), read once by a caller that asks about many lines). */
    public static function before(BankStatementLine $line, ?CarbonImmutable $switchOver): bool
    {
        return $switchOver !== null && $line->txn_date->toDateString() < $switchOver->toDateString();
    }

    /** The books' switch-over date: a line dated before it is outside the books; null while the books are not set up. */
    public function switchOver(): ?CarbonImmutable
    {
        return $this->books->switchOverDate();
    }
}

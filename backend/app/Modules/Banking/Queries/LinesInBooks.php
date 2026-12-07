<?php

declare(strict_types=1);

namespace App\Modules\Banking\Queries;

use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Ledger\Contracts\BooksSetup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one rule of which statement lines are in the books (Phase F review I-2), so the reads cannot drift: a line dated
 * before the books' switch-over date is outside them. The opening balance already holds what it moved, so it is never
 * matched (MatchReads' open lines, the matcher, MatchByHand), never counted as unmatched (the counts, the home card,
 * completing a reconciliation), never a statement item in the figures (ReconciliationReads), and the Reconcile screen
 * shows it apart. The statement's own balances still hold it: they are the bank's figures (statementBalance()).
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
        $switchOver = $this->switchOver();
        if ($switchOver !== null) {
            $query->where($table.'.txn_date', '>=', $switchOver->toDateString());
        }
    }

    /** Whether $line is dated before the books began. */
    public function beforeBooks(BankStatementLine $line): bool
    {
        $switchOver = $this->switchOver();

        return $switchOver !== null && $line->txn_date->toDateString() < $switchOver->toDateString();
    }

    /** The books' switch-over date: a line dated before it is outside the books; null while the books are not set up. */
    public function switchOver(): ?CarbonImmutable
    {
        return $this->books->switchOverDate();
    }
}

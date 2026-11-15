<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use Illuminate\Support\Facades\DB;

/** Reads of the current school's setup state that no model covers (row-level security keeps them to it). */
final class SetupQueries
{
    /** The counter the Poster numbers journals from (as VerifyQueries reads it). */
    private const string JOURNAL_COUNTER = 'journal';

    /** Whether the journal counter has handed out a number in any year: a journal was posted, and committed. */
    public static function journalNumbersTaken(): bool
    {
        return DB::table('document_counters')->where('counter_key', self::JOURNAL_COUNTER)->exists();
    }

    /**
     * Takes the school's financial-years lock for the rest of the transaction (a transaction-scoped advisory lock):
     * every create of a year (CreateFiscalYear, so EnsureNextFiscalYear and Books setup) and the reset of Books
     * setup take it first, so a reset never misses a year the nightly job is making.
     */
    public static function lockFiscalYears(string $schoolId): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['fiscal_years:'.$schoolId]);
    }
}

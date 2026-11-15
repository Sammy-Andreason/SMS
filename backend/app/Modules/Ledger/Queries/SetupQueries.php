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
}

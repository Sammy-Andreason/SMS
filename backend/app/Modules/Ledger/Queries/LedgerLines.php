<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The posted lines as the Ledger's reads join them: `journal_lines l` with its journal `j`, and with its account `a`.
 * Every join matches the school as well as the id, so a missing school condition cannot slip into one read's copy.
 */
final class LedgerLines
{
    /** The lines joined to their journals. */
    public static function withJournals(): Builder
    {
        return DB::table('journal_lines as l')
            ->join('journals as j', fn (JoinClause $join) => $join->on('j.id', '=', 'l.journal_id')->on('j.school_id', '=', 'l.school_id'));
    }

    /** The lines joined to their journals and their accounts. */
    public static function joined(): Builder
    {
        return self::withJournals()
            ->join('ledger_accounts as a', fn (JoinClause $join) => $join->on('a.id', '=', 'l.account_id')->on('a.school_id', '=', 'l.school_id'));
    }
}

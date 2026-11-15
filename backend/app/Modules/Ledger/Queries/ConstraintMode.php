<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries;

use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use Illuminate\Support\Facades\DB;

/**
 * When the "a journal balances" check (JournalTriggers::BALANCE, deferred) runs. The Poster sets it immediate after
 * writing a journal's lines, so a bad journal fails inside the posting call, then deferred again, so the next
 * posting in the same transaction is checked at its own call too, and its journal can be written before its lines.
 * Other deferred checks of the transaction (a payment's lines, C7a) are left as they are.
 */
final class ConstraintMode
{
    /**
     * Runs the balance check now, for every journal written so far in the transaction, and defers it again, in one
     * round trip; with $all, every deferred constraint, as a commit would run them (the tests' runDeferredChecks). A
     * failing check throws its QueryException there (PostgreSQL then leaves the mode as it was).
     */
    public static function check(bool $all = false): void
    {
        DB::unprepared($all
            ? 'set constraints all immediate; set constraints all deferred'
            : 'set constraints '.JournalTriggers::BALANCE.' immediate; set constraints '.JournalTriggers::BALANCE.' deferred');
    }
}

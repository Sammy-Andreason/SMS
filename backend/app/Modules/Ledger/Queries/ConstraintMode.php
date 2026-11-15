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
    /** Runs the check now, for every journal written so far in the transaction. */
    public static function immediate(): void
    {
        DB::statement('set constraints '.JournalTriggers::BALANCE.' immediate');
    }

    public static function deferred(): void
    {
        DB::statement('set constraints '.JournalTriggers::BALANCE.' deferred');
    }
}

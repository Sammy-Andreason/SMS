<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * When deferred constraint checks run. A module's Action runs its own deferred check at the end of its own call
 * (the ledger's journal balance after the Poster writes the lines; a payment's lines in C7a), so a bad document fails
 * inside the call that wrote it and not at a commit far away, then defers it again, so a second document in the same
 * transaction is checked at its own call too. Other deferred checks of the transaction are left as they are.
 * checkAll() runs every deferred check, as a commit would (the tests' runDeferredChecks and after-each check).
 * A failing check throws its QueryException there, and PostgreSQL leaves the mode as it was (deferred).
 */
final class ConstraintMode
{
    /** Runs $constraint's deferred checks now, for every row written so far in the transaction, and defers it again. */
    public static function check(string $constraint): void
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $constraint) !== 1) {
            throw new LogicException("[{$constraint}] is not a constraint name.");
        }

        // Two statements: SET CONSTRAINTS cannot share a prepared statement. A failing first one leaves the second unrun.
        DB::statement("set constraints {$constraint} immediate");
        DB::statement("set constraints {$constraint} deferred");
    }

    /** Runs every deferred check now, as a commit would, and defers them again. */
    public static function checkAll(): void
    {
        DB::unprepared('set constraints all immediate; set constraints all deferred');
    }
}

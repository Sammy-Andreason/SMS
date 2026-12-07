<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Modules\Ledger\Queries\Schema\MoneyLineTriggers;

/**
 * The Ledger's guard on a table of another module that matches its rows against journal lines on a money account (plan
 * F3a, M2: Banking's `bank_matches`, which may not name `journal_lines`, not even in a migration). Called from that
 * module's migration; installs a Ledger-owned row trigger, `{table}_within_journal_line`, fired after each insert, that
 * refuses a row unless its journal line (`$lineColumn`, a plain uuid with no foreign key) is a line of the row's own
 * school, on the account `$accountColumn` names, on the side `$sideColumn` names (Side's value), and unless the rows not voided (`$voidedColumn` null) on that
 * line add up (`$amountColumn`) to no more than the line's amount. Rows of one journal line are counted under a
 * transaction advisory lock of the line, as journal lines cannot be row-locked. A line of a cancelled journal (reversed,
 * or a reversal: MoneyLines) may be matched (plan F3b: a bounced cheque's deposit and bounce lines are matched by hand
 * to the voided receipt and its reversal); which matches on such a line still clear it is the matching module's read.
 *
 * The trigger is named after the table's own `{table}_within` so that, firing in name order, a table whose own trigger
 * takes its parent row's lock (Banking's bank details row) takes it before this one's lock.
 */
final class MoneyLineGuard
{
    public static function install(string $table, string $lineColumn, string $accountColumn, string $sideColumn, string $amountColumn, string $voidedColumn): void
    {
        MoneyLineTriggers::install($table, $lineColumn, $accountColumn, $sideColumn, $amountColumn, $voidedColumn);
    }

    /** The guard's trigger on $table, the name its refusals carry. */
    public static function name(string $table): string
    {
        return MoneyLineTriggers::name($table);
    }
}

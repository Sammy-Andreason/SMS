<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use LogicException;

/**
 * A statement's lines in time order, oldest first (F2 fix round 2): many banks list the newest line first. The dates
 * decide when they can: a file whose first line is later than its last is newest first and turned round; one whose
 * first line is earlier is oldest first and kept. Only when the first and last lines share a day do the running
 * balances decide (oldest first tried before newest first). So the same statement gives the same lines, line numbers
 * and hashes (the ordinal of identical lines of a day counted in time order) whichever way the file lists them.
 *
 * Refusals (F2 fix round 3): when the printed running balances follow in the order the dates give only read the
 * other way, the dates and the balances disagree (`disagrees`, refused as `file|banking.statement.order_disagrees`,
 * never turned round); when they follow in neither order, the line where the order the dates give stops is returned
 * (`file|banking.statement.balance_mismatch_at`).
 */
final class StatementOrder
{
    /**
     * @return array{ParsedStatement, ParsedLine|null, bool} the statement in time order; the first line whose running
     *                                                       balance does not follow, or null; whether the dates and
     *                                                       the balances disagree on the order
     */
    public static function of(ParsedStatement $statement): array
    {
        $balances = $statement->balances ?? throw new LogicException('A statement is put in order with its balances.');
        $lines = $statement->lines;
        $reversed = new ParsedStatement($statement->from, $statement->to, $balances, array_reverse($lines));
        if ($lines === []) {
            return [$statement, null, false];
        }
        $order = $lines[0]->date->getTimestamp() <=> $lines[count($lines) - 1]->date->getTimestamp();
        $forward = $balances->firstMismatch($lines);
        $backward = $balances->firstMismatch($reversed->lines);

        return match (true) {
            // Oldest first by the dates.
            $order < 0 => $forward === null ? [$statement, null, false] : [$statement, $backward === null ? null : $forward, $backward === null],
            // Newest first by the dates.
            $order > 0 => $backward === null ? [$reversed, null, false] : [$statement, $forward === null ? null : $backward, $forward === null],
            // One day: the balances decide.
            $forward === null => [$statement, null, false],
            $backward === null => [$reversed, null, false],
            default => [$statement, $forward, false],
        };
    }
}

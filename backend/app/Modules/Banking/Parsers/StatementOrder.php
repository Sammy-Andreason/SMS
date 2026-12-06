<?php

declare(strict_types=1);

namespace App\Modules\Banking\Parsers;

use LogicException;

/**
 * A statement's lines in time order, oldest first (F2 fix round 2): many banks list the newest line first. The order
 * is told from the dates (the first line later than the last: newest first) and the running balances: each order is
 * tried that its dates allow, oldest first before newest first. So the same statement gives the same lines, line
 * numbers and hashes (the ordinal of identical lines of a day counted in time order) whichever way the file lists
 * them. When the printed running balances follow in no order, the line where the detected order stops is returned
 * with the file's order, for the refusal (`file|banking.statement.balance_mismatch_at`).
 */
final class StatementOrder
{
    /**
     * @return array{ParsedStatement, ParsedLine|null} the statement in time order, and the first line whose running
     *                                                 balance does not follow (null when every one does)
     */
    public static function of(ParsedStatement $statement): array
    {
        $balances = $statement->balances ?? throw new LogicException('A statement is put in order with its balances.');
        $lines = $statement->lines;
        $newestFirst = $lines !== [] && $lines[0]->date->greaterThan($lines[count($lines) - 1]->date);
        $forward = $balances->firstMismatch($lines);
        if (! $newestFirst && $forward === null) {
            return [$statement, null];
        }

        $reversed = array_reverse($lines);
        $backward = $balances->firstMismatch($reversed);
        if ($backward === null) {
            return [new ParsedStatement($statement->from, $statement->to, $balances, $reversed), null];
        }

        return [$statement, $newestFirst ? $backward : $forward];
    }
}

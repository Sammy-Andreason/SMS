<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use Carbon\CarbonImmutable;

/**
 * The journal lines on the current school's money accounts (plan F3a, M2, M3), for Banking's matching and
 * reconciliation, which may not read the journals themselves. A plain read; it locks nothing (journal lines are
 * insert-only and cannot be locked).
 */
interface MoneyLines
{
    /**
     * The lines on the money account $accountId (any money kind, archived or not) of journals dated from $from (the
     * first, when null) to $to, both days counted, in posting order (entry date, then journal, then line). A LogicException
     * for an account that is not a money account.
     *
     * @return list<MoneyLine>
     */
    public function on(string $accountId, ?CarbonImmutable $from, CarbonImmutable $to): array;

    /**
     * The lines of $lineIds that are on a money account of the school, by id; any other id (another account's line,
     * another school's, none, not a uuid) is left out.
     *
     * @param  list<string>  $lineIds
     * @return array<string, MoneyLine>
     */
    public function byIds(array $lineIds): array;
}

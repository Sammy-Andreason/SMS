<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What one account moved over a range of days, from the posted lines (nothing stored; C14): what a module's report
 * ties its own figures to (fee income by head to each income account, the collections to the deposit accounts' debits
 * of the fee payments' journals). Both ends of the range are included, read by the journals' entry dates. A plain read
 * of the current school's books.
 */
interface AccountTotals
{
    /**
     * The account's net movement from $from to $to, signed by its normal side (Calculation\NormalSide): debits less
     * credits for an asset or an expense, credits less debits for any other type; it can be negative. Nothing for a
     * text that is no account id; an id that is not an account of the school is a programming error (LogicException).
     */
    public function net(string $accountId, CarbonImmutable $from, CarbonImmutable $to): Money;

    /**
     * The account's debits from $from to $to (a reversal of a debit is a credit, so it stays in), as net() reads; with
     * $sourceTypes, only the debits of journals of those source types (`fees.payment`: what the fee payments and their
     * voids put there, review I2), so a module ties to its own journals and prints the rest apart.
     *
     * @param  list<string>|null  $sourceTypes
     */
    public function debits(string $accountId, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes = null): Money;

    /**
     * Each of $accountIds' code and name (`1100 Bank account 1`), archived or not and of any type, by id; ids that are
     * no account of the school are left out (review M7: a report names every account it prints).
     *
     * @param  list<string>  $accountIds
     * @return array<string, string>
     */
    public function labels(array $accountIds): array;
}

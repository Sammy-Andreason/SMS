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
     * The account's balance as of the end of $asOf (its lines on journals dated $asOf or before), or of everything
     * posted when null, signed by its normal side as net() is (plan E4, M7: the petty cash float a voucher may not
     * overdraw, and a cash count's ledger figure); it can be negative. Nothing for a text that is no account id; an id
     * that is not an account of the school is a programming error (LogicException). A plain read: a caller that must
     * not race another writer serialises them itself (Payables' petty cash lock), never by locking the account row.
     */
    public function balance(string $accountId, ?CarbonImmutable $asOf = null): Money;

    /**
     * The account's balance at the end of the day before $from, and its net movement on each day with lines from $from
     * to $to (both included; to everything posted when null), signed as net(): two reads, one of them grouped by day
     * (plan E4, M7: the lowest end-of-day balance a petty cash voucher dated back may not take below nothing, and the
     * float's running balance). Nothing for a text that is no account id; another school's id is a programming error
     * (LogicException).
     */
    public function dailyMovements(string $accountId, CarbonImmutable $from, ?CarbonImmutable $to = null): DailyMovements;

    /**
     * The account's debits from $from to $to (a reversal of a debit is a credit, so it stays in), as net() reads; with
     * $sourceTypes, only the debits of journals of those source types (`fees.payment`: what the fee payments and their
     * voids put there, review I2), so a module ties to its own journals and prints the rest apart.
     *
     * @param  list<string>|null  $sourceTypes
     */
    public function debits(string $accountId, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes = null): Money;

    /**
     * debits() of each of $accountIds, in one read, by account id; an account with no such debit reads nothing (Payables'
     * expenses by account ties every account it prints at once, E5 review m4). Ids that are no uuid are left out.
     *
     * @param  list<string>  $accountIds
     * @param  list<string>|null  $sourceTypes
     * @return array<string, Money>
     */
    public function debitsByAccount(array $accountIds, CarbonImmutable $from, CarbonImmutable $to, ?array $sourceTypes = null): array;

    /**
     * Each of $accountIds' code and name (`1100 Bank account 1`), archived or not and of any type, by id; ids that are
     * no account of the school are left out (review M7: a report names every account it prints).
     *
     * @param  list<string>  $accountIds
     * @return array<string, string>
     */
    public function labels(array $accountIds): array;
}

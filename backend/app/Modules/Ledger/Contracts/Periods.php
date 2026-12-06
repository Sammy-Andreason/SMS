<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use Carbon\CarbonImmutable;

/**
 * The current school's months, as the modules that post ask about them: a payment form that offers "post on
 * today's date instead", an Action that numbers its document per financial year.
 */
interface Periods
{
    /** Whether $date lies in a month of the books that is open. */
    public function isOpen(CarbonImmutable $date): bool;

    /** The first day of the earliest open month, or null when no month is open. */
    public function earliestOpenDate(): ?CarbonImmutable;

    /**
     * The name of the financial year $date lies in (`2027`, `2027-28`): the numbering scope of journals, receipts
     * and vouchers. Refuses (`entry_date`, `ledger.period_closed`) a date in no financial year.
     */
    public function fiscalYearName(CarbonImmutable $date): string;

    /**
     * The first and last day of the financial year named $name (`2027`, `2027-28`), or null when the books have none
     * by that name (C14: the receipt register reads a year's receipts by their entry dates). A plain read.
     *
     * @return array{CarbonImmutable, CarbonImmutable}|null
     */
    public function fiscalYearRange(string $name): ?array;

    /**
     * Holds the month of $date FOR SHARE until the transaction ends, so it cannot be closed under the caller, and
     * returns its financial year's name. An Action that numbers its own document calls this before it takes that
     * number, so the period is locked before any counter (design 5.5, steps 7 and 8); the Poster takes the same lock.
     * Throws Platform\Database\NotInTransaction outside a transaction, and refuses (`entry_date`,
     * `ledger.period_closed`) a date whose month is closed or not in the books; for one not in the books the refusal's
     * `noMonth` is true.
     */
    public function lockOpen(CarbonImmutable $date): string;

    /**
     * The day an entry made now is posted on, its month held open (design 5.4, D19; the one rule of RecordPayment and
     * PayBills), and that month's financial year name: $date while its month is open; when it is closed and $postToday,
     * the school's today (the caller keeps $date as the fact date); else refused as $closedKey on $dateField. A $date in
     * no month of the books is $missingKey on $dateField, never answered with today. With today's month closed too the
     * ledger's own refusal stands (`entry_date`, `ledger.period_closed`); today in no month is $missingKey on
     * `entry_date`. Needs the caller's transaction, as lockOpen().
     *
     * @return array{CarbonImmutable, string}
     */
    public function lockOpenOrToday(CarbonImmutable $date, bool $postToday, string $dateField, string $closedKey, string $missingKey): array;

    /**
     * The day a reversal of an entry posted on $original lands (design 3.14), its month held FOR SHARE until the
     * transaction ends: $original's month is locked if it is open, and when it is closed (already, in which case it is
     * not tried, or by the time the lock is taken, so a close that commits between a page's question and the void is
     * no refusal) the school's today's month is locked instead; the day held is returned as a calendar day. An original in no month of the books counts as
     * closed (isOpen() is false), so it lands on today too; today's month closed, or today in no month of the books, is
     * the ledger's own refusal (`entry_date`, `ledger.period_closed`). Poster::reverse() with
     * no date and Poster::reverseSource() take it themselves; an Action that reverses several journals (a fee
     * payment's) calls it for each first, in the order of their reversalDay(). Needs the caller's transaction, as
     * lockOpen().
     */
    public function lockReversalDay(CarbonImmutable $original): CarbonImmutable;

    /**
     * The day a reversal of an entry posted on $original would land now: $original while its month is open, else the
     * school's today, each as a calendar day. A plain read with no lock, for a page that asks before it offers Void
     * (VoidBill::allows()), and for the order a caller of lockReversalDay() takes several months in (VoidPayment); an
     * Action never reverses on it, it calls lockReversalDay() or lets the Poster take the day.
     */
    public function reversalDay(CarbonImmutable $original): CarbonImmutable;
}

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

    /**
     * The first day of the earliest open month, or null when no month is open. With $onOrAfter, the earliest open
     * day on or after it (the first day of the first open month ending on or after it, or $onOrAfter itself when its
     * own month is open): a module asks from the switch-over date, since the months before it may be open but take
     * no posting (D19).
     */
    public function earliestOpenDate(?CarbonImmutable $onOrAfter = null): ?CarbonImmutable;

    /**
     * The name of the financial year $date lies in (`2027`, `2027-28`): the numbering scope of journals, receipts
     * and vouchers. Refuses (`entry_date`, `ledger.period_closed`) a date in no financial year.
     */
    public function fiscalYearName(CarbonImmutable $date): string;

    /**
     * Holds the month of $date FOR SHARE until the transaction ends, so it cannot be closed under the caller, and
     * returns its financial year's name. An Action that numbers its own document calls this before it takes that
     * number, so the period is locked before any counter (design 5.5, steps 7 and 8); the Poster takes the same lock.
     * Throws Platform\Database\NotInTransaction outside a transaction, and refuses (`entry_date`,
     * `ledger.period_closed`) a date whose month is closed or not in the books.
     */
    public function lockOpen(CarbonImmutable $date): string;
}

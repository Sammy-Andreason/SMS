<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Platform\Money\Money;

/**
 * Under the school's total for a year (C12 review I4, ruled: fee status stays per year, reconciled under the total):
 * what is owed on other years' charges ($otherOutstanding), the advance held by students with no enrolment that year
 * ($otherAdvance), and the books' totals of Fees receivable and Fees received in advance ($booksReceivable,
 * $booksAdvance). The year's outstanding plus the other years' is the books' receivable, and the year's advance plus
 * the others' is the books' advance, to the chhetrum ($ties: what ledger:verify checks per student, summed).
 */
final readonly class FeeStatusReconciliation
{
    public bool $ties;

    public function __construct(
        public Money $yearOutstanding,
        public Money $otherOutstanding,
        public Money $booksReceivable,
        public Money $yearAdvance,
        public Money $otherAdvance,
        public Money $booksAdvance,
    ) {
        $this->ties = $yearOutstanding->plus($otherOutstanding)->equals($booksReceivable) && $yearAdvance->plus($otherAdvance)->equals($booksAdvance);
    }
}

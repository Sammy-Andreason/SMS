<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One row of a student's statement (StudentStatement): the day its journal was posted on, its kind (`charge`,
 * `concession`, `cancellation`, `write_off`, `adjustment_reversed`, `payment`, `payment_voided`, `refund_paid`,
 * `refund_voided`, or `refund_held`: a refund asked for or approved and not yet paid, a memo that moves nothing), what
 * it says, its document's number when it has one, what it adds to what the student owes (debit) or takes off it
 * (credit), and the running balance after it: what the student owes less what they hold in advance (negative: in
 * credit).
 */
final readonly class StatementRow
{
    public function __construct(
        public CarbonImmutable $on,
        public string $kind,
        public string $description,
        public ?string $reference,
        public Money $debit,
        public Money $credit,
        public Money $balance,
        public bool $memo = false,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\People\Models\Student;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A student's fee statement (StudentStatement::for()): the period ($from, $to; null: from the first row, to now), the
 * balance brought forward (the rows before $from), the rows with their running balance, the closing balance, and the
 * tie-out to the books as of $to: what the books say the student owes (`fees.receivable`) and holds (`fees.advance`,
 * what they hold: refunds paid are out of it), the one less the other ($ledger), and the closing balance less it
 * ($difference, which must be nothing). $usableAdvance is what the student may still use or have back: the books'
 * advance less the refunds asked for or approved and not yet paid ($refundsHeld; carry C10b/C12-1); both null for a
 * statement to a past day (refunds are read as they stand today, review M3). $to is never null: with no last day the
 * statement stops at today (review M9).
 */
final readonly class Statement
{
    /** @param  list<StatementRow>  $rows */
    public function __construct(
        public Student $student,
        public ?CarbonImmutable $from,
        public CarbonImmutable $to,
        public Money $opening,
        public array $rows,
        public Money $closing,
        public Money $receivable,
        public Money $advance,
        public Money $ledger,
        public Money $difference,
        public ?Money $refundsHeld,
        public ?Money $usableAdvance,
    ) {}
}

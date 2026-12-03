<?php

declare(strict_types=1);

namespace App\Modules\Fees\Import;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One checked row of the opening balances import (C15): the sheet's row number, the student it names, the amount, and
 * its original due date for arrears (null for a credit: simplify #10), and whether their fee enrolment is to be marked
 * not billed.
 */
final readonly class OpeningRow
{
    public function __construct(
        public int $row,
        public string $studentId,
        public Money $amount,
        public ?CarbonImmutable $dueOn,
        public bool $notBilled,
    ) {}

    public function isCredit(): bool
    {
        return $this->dueOn === null;
    }
}

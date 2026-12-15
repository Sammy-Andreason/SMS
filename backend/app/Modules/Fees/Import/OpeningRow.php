<?php

declare(strict_types=1);

namespace App\Modules\Fees\Import;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One checked row of the opening balances import (C15): the sheet's row number, the student it names, the amount of
 * their arrears or credit (null when the row has only a deposit), its original due date for arrears (null for a
 * credit: simplify #10), whether their fee enrolment is to be marked not billed, and the security deposit held for
 * them (pilot plan B2.3; null when none). A row has at least one of the amount and the deposit.
 */
final readonly class OpeningRow
{
    public function __construct(
        public int $row,
        public string $studentId,
        public ?Money $amount,
        public ?CarbonImmutable $dueOn,
        public bool $notBilled,
        public ?Money $deposit = null,
    ) {}

    public function isCredit(): bool
    {
        return $this->amount !== null && $this->dueOn === null;
    }

    public function isArrears(): bool
    {
        return $this->amount !== null && $this->dueOn !== null;
    }

    /** Whether the row takes an opening number (a credit or a deposit): Counter order puts those before any arrears. */
    public function takesOpeningNumber(): bool
    {
        return $this->isCredit() || $this->deposit !== null;
    }
}

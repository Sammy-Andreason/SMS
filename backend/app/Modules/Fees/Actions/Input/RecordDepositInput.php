<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Input;

use App\Modules\Fees\PaymentMethod;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What the deposit form submits (pilot plan B2.2a): its own id (a UUIDv7 made when the form opens, design 5.3), the
 * student, the amount, the bank's date, the method, the money account it was paid into, the bank journal number (or
 * cheque number) as typed, the accountant's "the same transfer" (R22: the number may be on a fee receipt or a
 * sibling's deposit of one transfer), "post on today's date instead" for a closed month (D19), who paid and a note.
 */
final readonly class RecordDepositInput
{
    public function __construct(
        public string $id,
        public string $studentId,
        public Money $amount,
        public CarbonImmutable $receivedOn,
        public PaymentMethod $method,
        public string $depositAccountId,
        public ?string $bankRef,
        public bool $sameTransfer = false,
        public bool $postOnToday = false,
        public ?string $payerName = null,
        public ?string $note = null,
    ) {}
}

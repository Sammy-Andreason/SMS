<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Input;

use App\Modules\Fees\PaymentMethod;
use Carbon\CarbonImmutable;

/**
 * What the payment form submits (design 7.4): its own id (a UUIDv7 made when the form mounts, design 5.3), the bank's
 * date, the method, the money account it was paid into, the bank journal number (or cheque number) as typed, who
 * paid and a note, and its lines by student. The payment's amount is the sum of its lines. `postOnToday` is the
 * clerk's "post on today's date instead" for a closed month (C7b, D19). `lineBankId`: opened from a bank statement
 * line, the ledger account id of the line's bank, the only account the payment may go into (live re-test N6).
 */
final readonly class RecordPaymentInput
{
    /**
     * @param  list<PaymentLineInput>  $lines
     */
    public function __construct(
        public string $id,
        public CarbonImmutable $receivedOn,
        public PaymentMethod $method,
        public ?string $depositAccountId,
        public ?string $bankRef,
        public ?string $payerName,
        public ?string $note,
        public array $lines,
        public bool $postOnToday = false,
        public ?string $lineBankId = null,
    ) {}
}

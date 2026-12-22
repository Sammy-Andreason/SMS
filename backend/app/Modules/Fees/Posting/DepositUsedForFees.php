<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P22 (pilot plan B2.4b; spec 4.2; plan N5): the part of a student's security deposit used for their fees, posted when
 * the release is approved, as the record of the fee payment from the deposit it becomes (method `deposit`, into no
 * money account). Security deposits held is debited for the student, and Fees received in advance credited for them:
 * the payment's line holds it as advance, and ApplyAdvance settles the oldest open charges with it at once (P8).
 * Dated the approval day, and keyed as any payment's record is (`fees.payment`, the payment's id, `recorded`), so it
 * is posted once and a void of the release reverses it as a payment's.
 */
final class DepositUsedForFees
{
    public static function request(string $paymentId, string $studentId, Money $amount, CarbonImmutable $on, string $description): PostingRequest
    {
        $party = new PartyRef(PartyKind::Student, $studentId);

        return new PostingRequest($on, $description, PaymentRecorded::SOURCE_TYPE, $paymentId, PaymentRecorded::EVENT, [
            new PostingLine(AccountRef::mapping(DepositReceived::HELD), Side::Debit, $amount, $party),
            new PostingLine(AccountRef::mapping(PaymentRecorded::ADVANCE), Side::Credit, $amount, $party),
        ]);
    }
}

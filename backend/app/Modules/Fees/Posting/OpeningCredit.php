<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P7 (design 3.16, 4.4): a student's credit brought in from the old books, as an opening credit (a payment of method
 * `opening`, into no money account). Opening balance equity (3900) is debited the amount, and Fees received in
 * advance credited it for the student: money held for them on the switch-over date, never money received in these
 * books. An opening journal (`kind = opening`), dated the switch-over date and keyed as every payment's record is
 * (`fees.payment`, the payment's id, `recorded`), so it is posted once and a void reverses it as any payment's.
 */
final class OpeningCredit
{
    public static function request(string $paymentId, string $studentId, Money $amount, CarbonImmutable $switchOver, string $description): PostingRequest
    {
        return new PostingRequest($switchOver, $description, PaymentRecorded::SOURCE_TYPE, $paymentId, PaymentRecorded::EVENT, [
            new PostingLine(AccountRef::mapping(ChartAccounts::OPENING_EQUITY), Side::Debit, $amount),
            new PostingLine(AccountRef::mapping(PaymentRecorded::ADVANCE), Side::Credit, $amount, new PartyRef(PartyKind::Student, $studentId)),
        ], PostingKind::Opening);
    }
}

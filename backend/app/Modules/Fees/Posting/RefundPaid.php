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
 * P10 (design 4.4): a refund of advance paid (D25). Fees received in advance is debited for the student, and the money
 * account it was paid from (the bank, or cash on hand) credited; nothing is income or expense. Posted when the refund
 * is marked paid, never when it is approved; dated the day it was paid, and keyed (`fees.refund`, the refund's id,
 * `paid`), so the journal is posted once. Its void reverses this journal.
 */
final class RefundPaid
{
    public const string SOURCE_TYPE = 'fees.refund';

    public const string EVENT = 'paid';

    public static function request(string $refundId, string $studentId, Money $amount, CarbonImmutable $paidOn, string $paidFromAccountId, string $description): PostingRequest
    {
        return new PostingRequest($paidOn, $description, self::SOURCE_TYPE, $refundId, self::EVENT, [
            new PostingLine(AccountRef::mapping(PaymentRecorded::ADVANCE), Side::Debit, $amount, new PartyRef(PartyKind::Student, $studentId)),
            new PostingLine(AccountRef::id($paidFromAccountId), Side::Credit, $amount),
        ]);
    }
}

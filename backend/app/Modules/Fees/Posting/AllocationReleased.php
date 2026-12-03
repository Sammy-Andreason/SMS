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
 * P9 (design 4.4): an allocation of a standing payment released back to the student's advance (a paid charge
 * cancelled, C10a): Fees receivable is debited and Fees received in advance credited, both for the student. No money
 * moves and nothing is income. Dated the day it is released, and keyed by the releasing row (`fees.allocation`, its
 * id, `released`), not by the allocation it releases, whose own P8 is keyed by that id: the two reversals a void
 * makes of them (`voided`) must not share a key. The releases a void makes post nothing of their own (design 4.4
 * notes): reversing the payment's journals already moves the money back.
 */
final class AllocationReleased
{
    public const string SOURCE_TYPE = 'fees.allocation';

    public const string EVENT = 'released';

    public static function request(string $releaseId, string $studentId, Money $amount, CarbonImmutable $releasedOn, string $description): PostingRequest
    {
        $party = new PartyRef(PartyKind::Student, $studentId);

        return new PostingRequest($releasedOn, $description, self::SOURCE_TYPE, $releaseId, self::EVENT, [
            new PostingLine(AccountRef::mapping(ChargeIssued::RECEIVABLE), Side::Debit, $amount, $party),
            new PostingLine(AccountRef::mapping(PaymentRecorded::ADVANCE), Side::Credit, $amount, $party),
        ]);
    }
}

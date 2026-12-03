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
 * P8 (design 4.4): advance used later (D16). An allocation of a payment line's held money to a charge made after the
 * payment (`at_receipt` false): Fees received in advance is debited and Fees receivable credited, both for the
 * student. No money moves and nothing is income. Dated the day it is applied, and keyed (`fees.allocation`, the
 * allocation's id, `applied`), so the journal is posted once.
 */
final class AdvanceApplied
{
    public const string SOURCE_TYPE = 'fees.allocation';

    public const string EVENT = 'applied';

    public static function request(string $allocationId, string $studentId, Money $amount, CarbonImmutable $appliedOn, string $description): PostingRequest
    {
        $party = new PartyRef(PartyKind::Student, $studentId);

        return new PostingRequest($appliedOn, $description, self::SOURCE_TYPE, $allocationId, self::EVENT, [
            new PostingLine(AccountRef::mapping(PaymentRecorded::ADVANCE), Side::Debit, $amount, $party),
            new PostingLine(AccountRef::mapping(ChargeIssued::RECEIVABLE), Side::Credit, $amount, $party),
        ]);
    }
}

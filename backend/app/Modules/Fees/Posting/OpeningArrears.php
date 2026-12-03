<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P2 (design 3.16, 4.4): a student's arrears brought in from the old books. Fees receivable is debited the amount for
 * the student, and Opening balance equity (3900) credited it: what was owed on the switch-over date, never income of
 * these books. An opening journal (`kind = opening`), dated the switch-over date and keyed as every charge's issue is
 * (`fees.charge`, the charge's id, `issued`: a charge has one journal), so it is posted once.
 */
final class OpeningArrears
{
    /** The ledger mapping of Opening balance equity (3900). */
    public const string OPENING_EQUITY = 'ledger.opening_equity';

    public static function request(string $chargeId, string $studentId, Money $amount, CarbonImmutable $switchOver, string $description): PostingRequest
    {
        return new PostingRequest($switchOver, $description, ChargeIssued::SOURCE_TYPE, $chargeId, ChargeIssued::EVENT, [
            new PostingLine(AccountRef::mapping(ChargeIssued::RECEIVABLE), Side::Debit, $amount, new PartyRef(PartyKind::Student, $studentId)),
            new PostingLine(AccountRef::mapping(self::OPENING_EQUITY), Side::Credit, $amount),
        ], PostingKind::Opening);
    }
}

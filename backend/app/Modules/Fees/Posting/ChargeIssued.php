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
 * P1 (design 4.4): a charge issued. Fees receivable is debited the charge's amount for its student, and the fee
 * head's income account credited it: income is recognised when the charge is issued (D27, accrual D37). Dated the
 * day the charge is issued, and keyed (`fees.charge`, the charge's id, `issued`), so the journal is posted once.
 */
final class ChargeIssued
{
    public const string SOURCE_TYPE = 'fees.charge';

    public const string EVENT = 'issued';

    /** The ledger mapping of Fees receivable (a student-party control account). */
    public const string RECEIVABLE = 'fees.receivable';

    public static function request(string $chargeId, string $studentId, string $incomeAccountId, Money $amount, CarbonImmutable $issuedOn, string $description): PostingRequest
    {
        return new PostingRequest($issuedOn, $description, self::SOURCE_TYPE, $chargeId, self::EVENT, [
            new PostingLine(AccountRef::mapping(self::RECEIVABLE), Side::Debit, $amount, new PartyRef(PartyKind::Student, $studentId)),
            new PostingLine(AccountRef::id($incomeAccountId), Side::Credit, $amount),
        ]);
    }
}

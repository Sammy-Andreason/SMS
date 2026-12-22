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
 * P20 (pilot plan B2.5; spec 4.2): the refund part of a release of a student's security deposit paid back to the
 * family. Security deposits held is debited for the student (the school no longer owes it), and the money account it
 * was paid from (the bank, or cash on hand) credited; nothing is income or expense. Posted when the release is marked
 * paid, never when it is approved; dated the day it was paid, and keyed (`fees.deposit_release`, the release's id,
 * `paid`), so it is posted once. The same release's damages part posts under `kept` (P21); a void reverses this
 * journal under `refund_voided` (VoidDepositRelease::REFUND_VOIDED).
 */
final class DepositRefundPaid
{
    public const string SOURCE_TYPE = 'fees.deposit_release';

    public const string EVENT = 'paid';

    public static function request(string $releaseId, string $studentId, string $moneyAccountId, Money $amount, CarbonImmutable $paidOn, string $description): PostingRequest
    {
        return new PostingRequest($paidOn, $description, self::SOURCE_TYPE, $releaseId, self::EVENT, [
            new PostingLine(AccountRef::mapping(DepositReceived::HELD), Side::Debit, $amount, new PartyRef(PartyKind::Student, $studentId)),
            new PostingLine(AccountRef::id($moneyAccountId), Side::Credit, $amount),
        ]);
    }
}

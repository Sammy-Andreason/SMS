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
 * P21 (pilot plan B2.4b; spec 4.2): the part of a student's security deposit the school keeps for damages, posted when
 * the release is approved. Security deposits held is debited for the student (the school no longer owes it back), and
 * Deposits kept for damages credited (`fees.deposit_kept`, 4295 in the template: income of its own, R46). Dated the
 * approval day, and keyed (`fees.deposit_release`, the release's id, `kept`), so it is posted once; the refund part
 * of the same release posts under `paid` (P20, B2.5).
 */
final class DepositKept
{
    public const string SOURCE_TYPE = 'fees.deposit_release';

    public const string EVENT = 'kept';

    /** The ledger mapping of Deposits kept for damages (an income account). */
    public const string INCOME = 'fees.deposit_kept';

    public static function request(string $releaseId, string $studentId, Money $amount, CarbonImmutable $on, string $description): PostingRequest
    {
        return new PostingRequest($on, $description, self::SOURCE_TYPE, $releaseId, self::EVENT, [
            new PostingLine(AccountRef::mapping(DepositReceived::HELD), Side::Debit, $amount, new PartyRef(PartyKind::Student, $studentId)),
            new PostingLine(AccountRef::mapping(self::INCOME), Side::Credit, $amount),
        ]);
    }
}

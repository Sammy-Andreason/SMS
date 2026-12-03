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
 * P3 (design 4.4): a concession adjustment written with a new charge. The fee head's concession account (a contra
 * income, D8) is debited the adjustment's amount, and Fees receivable credited it for the student: the charge keeps
 * its gross amount (P1), so the books show gross fees, concessions and net. Dated the day the charge is issued, and
 * keyed (`fees.adjustment`, the adjustment's id, `applied`), so the journal is posted once. C10a posts P4 and P5
 * under the same source type and event.
 */
final class ConcessionApplied
{
    public const string SOURCE_TYPE = 'fees.adjustment';

    public const string EVENT = 'applied';

    public static function request(string $adjustmentId, string $studentId, string $concessionAccountId, Money $amount, CarbonImmutable $effectiveOn, string $description): PostingRequest
    {
        return new PostingRequest($effectiveOn, $description, self::SOURCE_TYPE, $adjustmentId, self::EVENT, [
            new PostingLine(AccountRef::id($concessionAccountId), Side::Debit, $amount),
            new PostingLine(AccountRef::mapping(ChargeIssued::RECEIVABLE), Side::Credit, $amount, new PartyRef(PartyKind::Student, $studentId)),
        ]);
    }
}

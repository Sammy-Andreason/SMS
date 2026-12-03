<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P3 (design 4.4): a concession adjustment written with a new charge. The fee head's concession account (a contra
 * income, D8) is debited the adjustment's amount, and Fees receivable credited it for the student: the charge keeps
 * its gross amount (P1), so the books show gross fees, concessions and net. Dated the day the charge is issued, and
 * keyed (`fees.adjustment`, the adjustment's id, `applied`: AdjustmentJournal, which P4 and P5 share), so the journal is
 * posted once.
 */
final class ConcessionApplied
{
    public const string SOURCE_TYPE = AdjustmentJournal::SOURCE_TYPE;

    public const string EVENT = AdjustmentJournal::EVENT;

    public static function request(string $adjustmentId, string $studentId, string $concessionAccountId, Money $amount, CarbonImmutable $effectiveOn, string $description): PostingRequest
    {
        return AdjustmentJournal::request(AccountRef::id($concessionAccountId), $adjustmentId, $studentId, $amount, $effectiveOn, $description);
    }
}

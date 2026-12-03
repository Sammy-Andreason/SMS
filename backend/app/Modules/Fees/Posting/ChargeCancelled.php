<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P4 (design 4.4): a cancellation adjustment, a credit note in effect. The fee head's income account is debited the
 * gross cancelled, and Fees receivable credited it for the student: the income P1 recognised comes out again, while
 * the charge keeps its gross amount. Dated the day it is cancelled, and keyed as every adjustment's
 * journal is (AdjustmentJournal: `fees.adjustment`, the adjustment's id, `applied`), so the journal is posted once.
 */
final class ChargeCancelled
{
    public static function request(string $adjustmentId, string $studentId, string $incomeAccountId, Money $amount, CarbonImmutable $cancelledOn, string $description): PostingRequest
    {
        return AdjustmentJournal::request(AccountRef::id($incomeAccountId), $adjustmentId, $studentId, $amount, $cancelledOn, $description);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P23 (pilot plan F2.2; spec 6.1, R33): a plan discount earned by paying in time (Actions\SettlePlanDiscount). The fee
 * head's concession account is debited the discount, as for a concession (P3: in reports it counts with them), and
 * Fees receivable credited it for the student. Dated the entry date of the payment, or the day of the advance pass,
 * that earned it; keyed (`fees.adjustment`, the adjustment's id, `applied`: AdjustmentJournal, which P3 to P5 share),
 * so it is posted once, and its reversal is found by the same key.
 */
final class PlanDiscountGiven
{
    public const string SOURCE_TYPE = AdjustmentJournal::SOURCE_TYPE;

    public const string EVENT = AdjustmentJournal::EVENT;

    public static function request(string $adjustmentId, string $studentId, string $concessionAccountId, Money $amount, CarbonImmutable $on, string $description): PostingRequest
    {
        return AdjustmentJournal::request(AccountRef::id($concessionAccountId), $adjustmentId, $studentId, $amount, $on, $description);
    }
}

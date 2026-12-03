<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P5 (design 4.4, D26): a write-off adjustment, approved by the principal. Bad debts written off (the ledger mapping
 * `fees.bad_debts`) is debited the amount, and Fees receivable credited it for the student: the fee was earned, so
 * its income stays, and the loss shows as an expense. Dated the day it is approved, and keyed as every adjustment's journal is
 * (AdjustmentJournal: `fees.adjustment`, the adjustment's id, `applied`), so the journal is posted once.
 */
final class ChargeWrittenOff
{
    /** The ledger mapping of Bad debts written off. */
    public const string BAD_DEBTS = 'fees.bad_debts';

    public static function request(string $adjustmentId, string $studentId, Money $amount, CarbonImmutable $writtenOffOn, string $description): PostingRequest
    {
        return AdjustmentJournal::request(AccountRef::mapping(self::BAD_DEBTS), $adjustmentId, $studentId, $amount, $writtenOffOn, $description);
    }
}

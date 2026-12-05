<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Fees\ChargeSource;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P4 (design 4.4): a cancellation adjustment, a credit note in effect. The fee head's income account is debited the
 * gross cancelled, and Fees receivable credited it for the student: the income P1 recognised comes out again, while
 * the charge keeps its gross amount. Dated the day it is cancelled, and keyed as every adjustment's
 * journal is (AdjustmentJournal: `fees.adjustment`, the adjustment's id, `applied`), so the journal is posted once.
 *
 * An opening balance's charge (C15) was never income (P2 credited Opening balance equity), so its cancellation is a
 * correction of the opening balance: opening() debits Opening balance equity instead (controller ruling C14 M2). An
 * ordinary posting: the Poster keeps only accumulated surplus (3100) to opening journals, and 3900 takes any.
 */
final class ChargeCancelled
{
    public static function request(string $adjustmentId, string $studentId, string $incomeAccountId, Money $amount, CarbonImmutable $cancelledOn, string $description): PostingRequest
    {
        return AdjustmentJournal::request(AccountRef::id($incomeAccountId), $adjustmentId, $studentId, $amount, $cancelledOn, $description);
    }

    /**
     * P4 of a charge from $source: of an opening balance's charge, opening() (never income); of any other, request()
     * on the head's income account. The one place the rule is written (simplify C15 #19).
     */
    public static function of(ChargeSource $source, string $adjustmentId, string $studentId, string $incomeAccountId, Money $amount, CarbonImmutable $cancelledOn, string $description): PostingRequest
    {
        return $source === ChargeSource::Opening
            ? self::opening($adjustmentId, $studentId, $amount, $cancelledOn, $description)
            : self::request($adjustmentId, $studentId, $incomeAccountId, $amount, $cancelledOn, $description);
    }

    /** The cancellation of an opening balance's charge: Opening balance equity debited, Fees receivable credited. */
    public static function opening(string $adjustmentId, string $studentId, Money $amount, CarbonImmutable $cancelledOn, string $description): PostingRequest
    {
        return AdjustmentJournal::request(AccountRef::mapping(ChartAccounts::OPENING_EQUITY), $adjustmentId, $studentId, $amount, $cancelledOn, $description);
    }
}

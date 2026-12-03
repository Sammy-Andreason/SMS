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
 * The journal of an adjustment of a charge (design 4.4, P3, P4, P5): one account debited the adjustment's amount
 * (the head's concession account, its income account, or bad debts), and Fees receivable credited it for the student.
 * Keyed (`fees.adjustment`, the adjustment's id, `applied`), so it is posted once; a reversal of it is found by this
 * key (ReverseAdjustment). ConcessionApplied, ChargeCancelled and ChargeWrittenOff name the debit.
 */
final class AdjustmentJournal
{
    public const string SOURCE_TYPE = 'fees.adjustment';

    public const string EVENT = 'applied';

    public static function request(AccountRef $debit, string $adjustmentId, string $studentId, Money $amount, CarbonImmutable $on, string $description): PostingRequest
    {
        return new PostingRequest($on, $description, self::SOURCE_TYPE, $adjustmentId, self::EVENT, [
            new PostingLine($debit, Side::Debit, $amount),
            new PostingLine(AccountRef::mapping(ChargeIssued::RECEIVABLE), Side::Credit, $amount, new PartyRef(PartyKind::Student, $studentId)),
        ]);
    }
}

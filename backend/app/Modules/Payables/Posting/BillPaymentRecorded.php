<?php

declare(strict_types=1);

namespace App\Modules\Payables\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Payables\Support\PayablesReady;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P13 (design 4.4; D39): a payment to a supplier. Accounts payable is debited for the supplier with what the payment
 * settles, its amount and the tax deducted; the money account it left is credited with the amount (one line: the line a
 * bank statement matches); Tax deducted at source payable is credited with the tax deducted, when there is any, held
 * there until it is remitted. Posted when it is recorded, on its entry date, keyed (`payables.bill_payment`, its id,
 * `recorded`), so it posts once; its void reverses it.
 */
final class BillPaymentRecorded
{
    public const string SOURCE_TYPE = 'payables.bill_payment';

    public const string EVENT = 'recorded';

    /** The mapping Tax deducted at source payable is reached by (the standard chart's 2200). */
    public const string TAX_WITHHELD = PayablesReady::TAX_WITHHELD;

    public static function request(string $paymentId, string $supplierId, Money $amount, Money $withheld, string $paidFromAccountId, CarbonImmutable $entryDate, string $description): PostingRequest
    {
        $lines = [
            new PostingLine(AccountRef::mapping(BillApproved::PAYABLE), Side::Debit, $amount->plus($withheld), new PartyRef(PartyKind::Supplier, $supplierId)),
            new PostingLine(AccountRef::id($paidFromAccountId), Side::Credit, $amount),
        ];
        if ($withheld->isPositive()) {
            $lines[] = new PostingLine(AccountRef::mapping(self::TAX_WITHHELD), Side::Credit, $withheld);
        }

        return new PostingRequest($entryDate, $description, self::SOURCE_TYPE, $paymentId, self::EVENT, $lines);
    }
}

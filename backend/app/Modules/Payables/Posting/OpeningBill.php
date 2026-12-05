<?php

declare(strict_types=1);

namespace App\Modules\Payables\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P12 (design 3.16, 4.4; D46): a bill the school owed a supplier in the old books, brought in at the switch-over.
 * Opening balance equity (3900) is debited, accounts payable credited for the supplier: what was owed on the
 * switch-over date, never an expense of these books. An opening journal (`kind = opening`), dated the switch-over
 * date and keyed as every bill's approval (`payables.bill`, the bill's id, `approved`), so it posts once and its void
 * reverses it as any bill's.
 */
final class OpeningBill
{
    public static function request(string $billId, string $supplierId, Money $amount, CarbonImmutable $switchOver, string $description): PostingRequest
    {
        return new PostingRequest($switchOver, $description, BillApproved::SOURCE_TYPE, $billId, BillApproved::EVENT, [
            new PostingLine(AccountRef::mapping(ChartAccounts::OPENING_EQUITY), Side::Debit, $amount),
            new PostingLine(AccountRef::mapping(BillApproved::PAYABLE), Side::Credit, $amount, new PartyRef(PartyKind::Supplier, $supplierId)),
        ], PostingKind::Opening);
    }
}

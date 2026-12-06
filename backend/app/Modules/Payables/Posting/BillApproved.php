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
 * P11 (design 4.4; D37, D38): a supplier's bill, approved. Each line's account (an expense, or equipment bought) is
 * debited, lines on the same account as one, in the order each account first appears; accounts payable is credited
 * with the whole bill for the supplier. Its full amount, no tax line. Posted when it is approved, on its entry date,
 * keyed (`payables.bill`, the bill's id, `approved`), so the journal is posted once; its void (E2b) reverses it.
 */
final class BillApproved
{
    public const string SOURCE_TYPE = 'payables.bill';

    public const string EVENT = 'approved';

    /** The event its void reverses it under (VoidBill), an opening bill's (P12) too. */
    public const string VOID_EVENT = 'voided';

    /** The mapping accounts payable is reached by (the standard chart's 2000). */
    public const string PAYABLE = PayablesReady::PAYABLE;

    /**
     * @param  list<array{account_id: string, amount: Money}>  $lines
     */
    public static function request(string $billId, string $supplierId, array $lines, CarbonImmutable $entryDate, string $description): PostingRequest
    {
        $byAccount = [];
        foreach ($lines as $line) {
            $id = $line['account_id'];
            $byAccount[$id] = new PostingLine(AccountRef::id($id), Side::Debit, isset($byAccount[$id]) ? $byAccount[$id]->amount->plus($line['amount']) : $line['amount']);
        }
        $total = Money::sum(array_map(fn (PostingLine $line): Money => $line->amount, $byAccount));
        $posting = [...array_values($byAccount), new PostingLine(AccountRef::mapping(self::PAYABLE), Side::Credit, $total, new PartyRef(PartyKind::Supplier, $supplierId))];

        return new PostingRequest($entryDate, $description, self::SOURCE_TYPE, $billId, self::EVENT, $posting);
    }
}

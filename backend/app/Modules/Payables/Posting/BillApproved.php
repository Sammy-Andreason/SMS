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

    /** The mapping accounts payable is reached by (the standard chart's 2000). */
    public const string PAYABLE = PayablesReady::PAYABLE;

    /**
     * @param  list<array{account_id: string, amount: Money}>  $lines
     */
    public static function request(string $billId, string $supplierId, array $lines, CarbonImmutable $entryDate, string $description): PostingRequest
    {
        $byAccount = [];
        foreach ($lines as $line) {
            $byAccount[$line['account_id']] = isset($byAccount[$line['account_id']]) ? $byAccount[$line['account_id']]->plus($line['amount']) : $line['amount'];
        }

        $posting = [];
        foreach ($byAccount as $accountId => $amount) {
            $posting[] = new PostingLine(AccountRef::id((string) $accountId), Side::Debit, $amount);
        }
        $posting[] = new PostingLine(AccountRef::mapping(self::PAYABLE), Side::Credit, Money::sum($byAccount), new PartyRef(PartyKind::Supplier, $supplierId));

        return new PostingRequest($entryDate, $description, self::SOURCE_TYPE, $billId, self::EVENT, $posting);
    }
}

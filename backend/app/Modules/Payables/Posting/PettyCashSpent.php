<?php

declare(strict_types=1);

namespace App\Modules\Payables\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P14 (design 4.4; D41): money spent from a petty cash float. The account it was spent on (an expense, or equipment: an
 * account a bill may be charged to) is debited, the float credited, each with the voucher's amount. Posted when the
 * voucher is recorded, on its entry date, keyed (`payables.petty_cash_voucher`, its id, `recorded`), so it posts once;
 * its void reverses it.
 */
final class PettyCashSpent
{
    public const string SOURCE_TYPE = 'payables.petty_cash_voucher';

    public const string EVENT = 'recorded';

    /** The source event of a void's reversal (VoidPettyCashVoucher), which the petty cash book reads too. */
    public const string VOID_EVENT = 'voided';

    public static function request(string $voucherId, string $expenseAccountId, string $pettyCashAccountId, Money $amount, CarbonImmutable $entryDate, string $description): PostingRequest
    {
        return new PostingRequest($entryDate, $description, self::SOURCE_TYPE, $voucherId, self::EVENT, [
            new PostingLine(AccountRef::id($expenseAccountId), Side::Debit, $amount),
            new PostingLine(AccountRef::id($pettyCashAccountId), Side::Credit, $amount),
        ]);
    }
}

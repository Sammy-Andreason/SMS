<?php

declare(strict_types=1);

namespace App\Modules\Banking\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P15 (design 4.4): money moved between two of the school's money accounts (cash banked, bank to bank, a petty cash
 * top-up). The receiving account is debited, the paying one credited, each with the transfer's amount. Posted when the
 * transfer is recorded, on its entry date, keyed (`banking.transfer`, its id, `recorded`), so it posts once; its void
 * reverses it.
 */
final class TransferRecorded
{
    public const string SOURCE_TYPE = 'banking.transfer';

    public const string EVENT = 'recorded';

    /** The source event of a void's reversal (VoidTransfer). */
    public const string VOID_EVENT = 'voided';

    public static function request(string $transferId, string $fromAccountId, string $toAccountId, Money $amount, CarbonImmutable $entryDate, string $description): PostingRequest
    {
        return new PostingRequest($entryDate, $description, self::SOURCE_TYPE, $transferId, self::EVENT, [
            new PostingLine(AccountRef::id($toAccountId), Side::Debit, $amount),
            new PostingLine(AccountRef::id($fromAccountId), Side::Credit, $amount),
        ]);
    }
}

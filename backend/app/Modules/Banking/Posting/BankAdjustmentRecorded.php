<?php

declare(strict_types=1);

namespace App\Modules\Banking\Posting;

use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P16 and P17 (design 4.4): what the bank did on its own. Money out (a bank charge, P16): the counter account (Bank
 * charges by default) is debited, the bank credited. Money in (interest, P17): the bank is debited, the counter account
 * (Bank interest earned by default) credited. Posted when the adjustment is recorded, keyed (`banking.adjustment`, its
 * id, `recorded`); its void reverses it.
 */
final class BankAdjustmentRecorded
{
    public const string SOURCE_TYPE = 'banking.adjustment';

    public const string EVENT = 'recorded';

    /** The source event of a void's reversal (VoidBankAdjustment). */
    public const string VOID_EVENT = 'voided';

    public static function request(string $adjustmentId, string $bankAccountId, AdjustmentDirection $direction, string $counterAccountId, Money $amount, CarbonImmutable $entryDate, string $description): PostingRequest
    {
        [$debit, $credit] = $direction === AdjustmentDirection::MoneyOut ? [$counterAccountId, $bankAccountId] : [$bankAccountId, $counterAccountId];

        return new PostingRequest($entryDate, $description, self::SOURCE_TYPE, $adjustmentId, self::EVENT, [
            new PostingLine(AccountRef::id($debit), Side::Debit, $amount),
            new PostingLine(AccountRef::id($credit), Side::Credit, $amount),
        ]);
    }
}

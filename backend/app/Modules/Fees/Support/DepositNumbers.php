<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Platform\Numbering\Numbering;

/**
 * How security deposit receipts are numbered (pilot plan B2.2a, R39): their own gapless counter per financial year,
 * apart from the fee receipts', and the money setting holding its pattern (`DEP-{FY}-{000000}`). Here, not on the
 * Action, so a query names them without importing an Action.
 */
final class DepositNumbers
{
    public const string COUNTER = 'deposit';

    public const string FORMAT = 'fees.deposit.format';

    /** The money setting holding the school's standard deposit amount (pilot plan B2.2a): the form's default, the report's "expected". */
    public const string AMOUNT_SETTING = 'fees.deposit.amount';

    /**
     * The bool setting (off by default) under which no part of a deposit is paid back while the student owes fees: the
     * school's no-due rule (RequestDepositRelease, ApproveDepositRelease).
     */
    public const string REFUND_NEEDS_NO_DUES_SETTING = 'fees.deposit.refund_needs_no_dues';

    /**
     * The next `DEP-` number of the financial year $year (its name, as the month lock answers it): taken after the
     * month's lock and before the journal's number (Counter order). RecordDeposit and ApproveDepositRelease.
     */
    public static function next(Numbering $numbering, string $year): string
    {
        return $numbering->formatted(self::COUNTER, self::FORMAT, $year)->number;
    }
}

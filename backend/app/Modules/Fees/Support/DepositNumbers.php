<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

/**
 * How security deposit receipts are numbered (pilot plan B2.2a, R39): their own gapless counter per financial year,
 * apart from the fee receipts', and the money setting holding its pattern (`DEP-{FY}-{000000}`). Here, not on the
 * Action, so a query names them without importing an Action.
 */
final class DepositNumbers
{
    public const string COUNTER = 'deposit';

    public const string FORMAT = 'fees.deposit.format';
}

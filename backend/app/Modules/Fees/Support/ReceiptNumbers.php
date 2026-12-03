<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

/**
 * How receipts are numbered (D28): the counter (Numbering, per financial year) and the setting holding the pattern.
 * RecordPayment takes the numbers; the receipt register (C14) reads them back. Here, not on the Action, so a query
 * names them without importing an Action (C13 review N1's rule).
 */
final class ReceiptNumbers
{
    /** The receipts' counter, per financial year. */
    public const string COUNTER = 'receipt';

    /** The receipt number format setting. */
    public const string FORMAT = 'fees.receipt.format';
}

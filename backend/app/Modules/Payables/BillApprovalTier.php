<?php

declare(strict_types=1);

namespace App\Modules\Payables;

use App\Platform\Money\Money;

/**
 * Who decides a bill (pilot spec 3.1, 3.2; plan B1.1): `standard`, a holder of payables.bill.approve (the principal),
 * or `high`, a holder of payables.bill.approve_high (a director), for a bill above the school's
 * `payables.bill.principal_limit`. Set on the bill when it is submitted (SubmitBill) or recorded (RecordOpeningBill),
 * from its amount alone, and kept from then on: moving the limit later never moves a bill already waiting.
 */
enum BillApprovalTier: string
{
    case Standard = 'standard';
    case High = 'high';

    /** The permission that decides a bill of this tier (Bill::approvalRule()). */
    public function permission(): string
    {
        return match ($this) {
            self::Standard => PayablesPermission::BILL_APPROVE,
            self::High => PayablesPermission::BILL_APPROVE_HIGH,
        };
    }

    /** The tier of a bill of $amount: high exactly when the principal's limit is set and $amount is above it. */
    public static function for(Money $amount, ?Money $principalLimit): self
    {
        return $principalLimit !== null && $amount->compare($principalLimit) > 0 ? self::High : self::Standard;
    }
}

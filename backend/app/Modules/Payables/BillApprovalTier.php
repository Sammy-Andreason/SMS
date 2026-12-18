<?php

declare(strict_types=1);

namespace App\Modules\Payables;

use App\Modules\Payables\Models\Bill;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;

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

    /*
     * The words for a bill of this tier (pilot browser test, Major 4): the standard tier's name the principal, a high
     * bill's a director. The one place a bill's page, its flash and its status line choose whom to name. Literal keys,
     * so the translation guard rail sees each (browser fix review m5).
     */

    /** The flash once the bill is sent for approval. */
    public function submittedKey(): string
    {
        return match ($this) {
            self::Standard => 'payables.bills.submitted',
            self::High => 'payables.bills.submitted_high',
        };
    }

    /** The status line while the bill waits for its decision. */
    public function waitingKey(): string
    {
        return match ($this) {
            self::Standard => 'payables.bill.state.submitted',
            self::High => 'payables.bill.state.submitted_high',
        };
    }

    /** The status line once the bill is rejected. */
    public function rejectedKey(): string
    {
        return match ($this) {
            self::Standard => 'payables.bill.state.rejected',
            self::High => 'payables.bill.state.rejected_high',
        };
    }

    /**
     * Every tier's deciding permission, in tier order: whoever holds one of them decides some bill.
     *
     * @return list<string>
     */
    public static function permissions(): array
    {
        return array_map(fn (self $tier): string => $tier->permission(), self::cases());
    }

    /** The tier of a bill of $amount under the school's `payables.bill.principal_limit` now (SubmitBill, RecordOpeningBill). */
    public static function forAmount(Money $amount, Settings $settings): self
    {
        return self::for($amount, $settings->moneyOrNull(Bill::PRINCIPAL_LIMIT_SETTING));
    }

    /** The tier of a bill of $amount: high exactly when the principal's limit is set and $amount is above it. */
    public static function for(Money $amount, ?Money $principalLimit): self
    {
        return $principalLimit !== null && $amount->compare($principalLimit) > 0 ? self::High : self::Standard;
    }
}

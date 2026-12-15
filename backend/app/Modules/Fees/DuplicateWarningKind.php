<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Why the duplicate check warns of a payment with the number typed, without refusing (design 5.2, R6): it is on
 * another deposit account, it is voided, or it is on the same account where it or the payment being typed is a
 * cheque; or (pilot plan B2.2a, R22) a standing security deposit into the same account has it, which the save refuses
 * unless the clerk ticks "the same transfer". The value is the suffix of its message key
 * (`fees.payment.reference_warning.<value>`).
 */
enum DuplicateWarningKind: string
{
    case OtherAccount = 'other_account';
    case Voided = 'voided';
    case Cheque = 'cheque';
    case Deposit = 'deposit';
}

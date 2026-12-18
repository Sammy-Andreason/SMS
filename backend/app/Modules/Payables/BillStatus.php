<?php

declare(strict_types=1);

namespace App\Modules\Payables;

/**
 * Where a supplier's bill stands (design 3.9, 6.3; D37, D40; plan E2a, M8): `draft` (the accountant's work in progress,
 * its lines rewritten freely), then `submitted` for the principal's decision when it is above the school's approval
 * limit, or straight to `approved` at or below it (approved at once under the submitter's name). An approved bill is
 * posted (P11) and frozen; a `rejected` one is final, corrected by a copy (a new draft). Only an approved bill (or one
 * withdrawn while waiting, E2b) is ever `void`.
 */
enum BillStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Void = 'void';

    /** Whether its details and lines may still change (SaveBill), and it may be submitted. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /**
     * What a screen says once a bill of $tier is submitted: approved at once at or below the limit, or sent to whoever
     * decides its tier (the principal, or a director above the principal's limit; BillApprovalTier::wordsKey()).
     */
    public function submittedMessageKey(BillApprovalTier $tier): string
    {
        return $this === self::Approved ? 'payables.bills.approved' : $tier->wordsKey('payables.bills.submitted');
    }
}

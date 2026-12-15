<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Where a parent's payment claim stands (F4; plan data model): `waiting` for accounts to check it against the bank,
 * then `confirmed` (recorded as a payment, F5) or `rejected` (with a reason). A checked claim never changes again (its
 * table's freeze trigger), and while it waits its journal number is taken (ClaimJournal).
 */
enum ClaimStatus: string
{
    case Waiting = 'waiting';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';

    public function label(): string
    {
        return (string) __('fees.claim.status.'.$this->value);
    }
}

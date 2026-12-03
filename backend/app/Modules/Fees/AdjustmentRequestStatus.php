<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Where a request to cancel or write off a charge stands (design 3.6, 6.3; plan N3): `submitted` (waiting for the
 * principal), then `approved` (the adjustment written and posted) or `rejected`. A decided request never changes
 * (its table's freeze trigger), and a charge has at most one submitted request at a time.
 */
enum AdjustmentRequestStatus: string
{
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
}

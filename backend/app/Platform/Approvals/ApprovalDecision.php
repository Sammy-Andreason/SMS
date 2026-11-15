<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

/** How an approvable document was decided (the `decision` column of approvable()). */
enum ApprovalDecision: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';
}

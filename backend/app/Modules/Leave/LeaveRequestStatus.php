<?php

declare(strict_types=1);

namespace App\Modules\Leave;

/**
 * Where a leave request stands: waiting for a decision, approved or rejected (its approval columns say by whom), or
 * cancelled by the staff member while it waited (T30: approved leave is never cancelled).
 */
enum LeaveRequestStatus: string
{
    case Waiting = 'waiting';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}

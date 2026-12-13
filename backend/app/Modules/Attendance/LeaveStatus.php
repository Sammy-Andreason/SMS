<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/**
 * Where a child's leave request stands: waiting for the roll-call taker, then accepted or declined by them, or
 * cancelled by a guardian while still waiting. Only waiting and accepted hold days (an overlap is refused against
 * them). Module-internal.
 */
enum LeaveStatus: string
{
    case Waiting = 'waiting';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    /** The statuses that hold the request's days. */
    public const array HOLDING = [self::Waiting, self::Accepted];

    public function isAnswered(): bool
    {
        return $this === self::Accepted || $this === self::Declined;
    }
}

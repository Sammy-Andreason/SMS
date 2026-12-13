<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/** The office's answer to a held mark event (S53): accepted (applied if still the latest, S24) or declined. */
enum ReviewDecision: string
{
    case Accepted = 'accepted';
    case Declined = 'declined';
}

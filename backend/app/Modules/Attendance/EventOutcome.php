<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/**
 * What became of a mark event when it arrived (ARCH 6.2): it set the mark, it lost to a later-recorded one, or it
 * waits for the office's review (too old, or in a finalised month). Kept as received; review sets its own columns
 * (S21).
 */
enum EventOutcome: string
{
    case Applied = 'applied';
    case Superseded = 'superseded';
    case HeldForReview = 'held_for_review';
}

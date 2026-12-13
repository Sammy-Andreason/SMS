<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\EventOutcome;

/** What ConflictRule::verdict() decides for an incoming mark event (ARCH 6.2). */
enum Verdict
{
    /** It beats the current winner and becomes the mark. */
    case Applied;

    /** The current winner was recorded later: it is kept, pointing at that winner. */
    case Superseded;

    /** Too old, or in a finalised month: kept for the office's review, the mark left alone. */
    case Held;

    /** The outcome the event is stored with. */
    public function outcome(): EventOutcome
    {
        return match ($this) {
            self::Applied => EventOutcome::Applied,
            self::Superseded => EventOutcome::Superseded,
            self::Held => EventOutcome::HeldForReview,
        };
    }
}

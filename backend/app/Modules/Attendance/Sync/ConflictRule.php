<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use Carbon\CarbonImmutable;

/**
 * The conflict rule of offline attendance (ARCH 6.2), pure: no database, no clock, no settings. Later-recorded wins,
 * "later" by the server's reckoning of each phone's clock; a mark event too old, or in a finalised month, is held for
 * the office (S23). Times are compared to the microsecond, as they are stored.
 */
final class ConflictRule
{
    /**
     * When the event was recorded, by the server's clock: the phone's own time of the mark moved by the phone's error
     * (received minus sent: the time on the wire is taken as nothing), never later than it was received. A phone three
     * hours slow or fast is corrected, because the error cancels out. In UTC.
     */
    public static function effective(CarbonImmutable $recordedAtDevice, CarbonImmutable $deviceSentAt, CarbonImmutable $receivedAt): CarbonImmutable
    {
        $received = self::micros($receivedAt);
        $effective = min(self::micros($recordedAtDevice) + ($received - self::micros($deviceSentAt)), $received);

        // After 1970, so the remainder is never negative.
        return CarbonImmutable::createFromTimestamp(intdiv($effective, 1_000_000), 'UTC')->setMicrosecond($effective % 1_000_000);
    }

    /**
     * Whether $a beats $current, the event whose mark stands: always when there is none (a session's default mark,
     * S20); else the greater effective time, then the later received time, then the greater id. An event never beats
     * itself.
     */
    public static function beats(IncomingEvent $a, ?IncomingEvent $current): bool
    {
        if ($current === null) {
            return true;
        }

        $order = self::micros($a->effective) <=> self::micros($current->effective);
        if ($order === 0) {
            $order = self::micros($a->receivedAt) <=> self::micros($current->receivedAt);
        }
        if ($order === 0) {
            $order = strcmp(strtolower($a->id), strtolower($current->id));
        }

        return $order > 0;
    }

    /**
     * Whether a mark event must wait for the office: its session's date more than $window school days before today
     * ($schoolDaysAgo, from SchoolCalendar::schoolDaysAgo), or in a finalised month.
     */
    public static function mustHold(int $schoolDaysAgo, int $window, bool $monthFinalised): bool
    {
        return $schoolDaysAgo > $window || $monthFinalised;
    }

    /** What becomes of $incoming: held first of all, else applied when it beats $current, else superseded. */
    public static function verdict(IncomingEvent $incoming, ?IncomingEvent $current, bool $held): Verdict
    {
        if ($held) {
            return Verdict::Held;
        }

        return self::beats($incoming, $current) ? Verdict::Applied : Verdict::Superseded;
    }

    /** Microseconds since 1970, in any zone. */
    private static function micros(CarbonImmutable $at): int
    {
        return $at->getTimestamp() * 1_000_000 + (int) $at->format('u');
    }
}

<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The only place that may ask what "today" is. The application runs in UTC;
 * a school's calendar day follows the school's own time zone.
 */
final class SchoolClock
{
    public function __construct(private readonly CurrentSchool $currentSchool) {}

    /** Midnight at the start of today in the current school's time zone. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->currentSchool->require()->timezone)->startOfDay();
    }

    /** An instant as the current school's wall clock shows it (for display). */
    public function local(DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone($this->currentSchool->require()->timezone);
    }

    /** The current instant, in UTC. */
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}

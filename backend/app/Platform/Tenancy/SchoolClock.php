<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use Carbon\CarbonImmutable;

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

    /** The current instant, in UTC. */
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }
}

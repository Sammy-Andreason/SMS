<?php

declare(strict_types=1);

namespace App\Modules\School;

/**
 * Where an academic year is in its life. A school has at most one current year. A closed year is reopened only by
 * ReopenYear (owner decision O11), which sends the current year back to upcoming.
 */
enum AcademicYearStatus: string
{
    case Upcoming = 'upcoming';
    case Current = 'current';
    case Closed = 'closed';
}

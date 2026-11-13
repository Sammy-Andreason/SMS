<?php

declare(strict_types=1);

namespace App\Modules\School;

/** Where an academic year is in its life. A school has at most one current year; a closed year stays closed. */
enum AcademicYearStatus: string
{
    case Upcoming = 'upcoming';
    case Current = 'current';
    case Closed = 'closed';
}

<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/**
 * A student's mark in one attendance session. A morning roll call marks present, absent or on leave; left early (with
 * the period they left at) lives on period marks (S44). Module-internal: other modules read attendance through
 * Attendance\Contracts.
 */
enum MarkStatus: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Leave = 'leave';
    case LeftEarly = 'left_early';
}

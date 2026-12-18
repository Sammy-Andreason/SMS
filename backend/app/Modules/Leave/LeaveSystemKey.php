<?php

declare(strict_types=1);

namespace App\Modules\Leave;

/** The starting leave types (StartingLeaveTypes), each seeded once per school. A type the school adds has none. */
enum LeaveSystemKey: string
{
    case Casual = 'casual';
    case Medical = 'medical';
    case Earned = 'earned';
    case Paternity = 'paternity';
    case Maternity = 'maternity';
}

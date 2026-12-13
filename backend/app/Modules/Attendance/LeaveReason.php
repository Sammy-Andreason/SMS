<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/**
 * Why a parent asks leave for a child (S34; the prototype's three). Other needs a note. Module-internal.
 */
enum LeaveReason: string
{
    case Sick = 'sick';
    case Family = 'family';
    case Other = 'other';

    public function label(): string
    {
        return __('child_leave.reason.'.$this->value);
    }
}

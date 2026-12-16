<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\Leave\Contracts\StaffAway;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use Carbon\CarbonImmutable;

/**
 * StaffAway read from the day's row and the approved requests, in T32's order: a present row first, then approved
 * leave, then the office's leave mark. Unlike StaffDayStatuses it also answers a day still to come (a child's leave
 * asked for next week goes to whoever stands in then), leaves a half day out (T35), and reads a leave row only when the
 * office wrote it: an approval's own mark follows its request, half day or not.
 */
final readonly class StaffAwayFromLeave implements StaffAway
{
    public function isAwayOn(string $staffId, CarbonImmutable $date): bool
    {
        $day = $date->toDateString();
        $row = StaffAttendanceDay::query()->where('staff_id', $staffId)->where('date', $day)->first();

        if ($row?->status === StaffDayStatus::Present) {
            return false;
        }

        if ($row?->status === StaffDayStatus::Leave && $row->source === StaffDaySource::Office) {
            return true;
        }

        return LeaveRequest::query()
            ->where('staff_id', $staffId)
            ->where('status', LeaveRequestStatus::Approved)
            ->where('half_day', false)
            ->where('from_date', '<=', $day)
            ->where('to_date', '>=', $day)
            ->exists();
    }
}

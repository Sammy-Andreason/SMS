<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\LeavePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Contracts\HomeCard;

/**
 * "Staff today" on the school home (plan D1; the spec's "Overview" on the web): how many staff are present, on leave,
 * absent and not marked yet today, each linking to the staff attendance screen. For whoever sees staff days
 * (staff.attendance.view): the principal, the school admin and support.
 */
final readonly class StaffTodayHomeCard implements HomeCard
{
    public function __construct(private CurrentSchool $school, private SchoolClock $clock, private StaffToday $staffToday) {}

    public function title(): string
    {
        return (string) __('staff_attendance.home.title');
    }

    public function permission(): string
    {
        return LeavePermission::ATTENDANCE_VIEW;
    }

    public function items(AccessContext $access): array
    {
        $url = route('leave.staff_attendance', ['school' => $this->school->require()]);
        $counts = $this->staffToday->on($this->clock->today())->counts();

        $items = [];
        foreach ($counts as $key => $count) {
            $items[] = ['label' => (string) __('staff_attendance.home.'.$key), 'count' => $count, 'url' => $url];
        }

        return $items;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Queries\StaffDayStatuses;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Contracts\HomeCard;
use App\Platform\Ui\Contracts\HomeCardNote;

/**
 * "Staff today" on the school home (plan D1; the spec's "Overview" on the web): how many staff are present, on leave,
 * absent and not marked yet today, each linking to the staff attendance screen. For whoever sees staff days
 * (staff.attendance.view): the principal, the school admin and support. On a day nobody works (a weekend, an
 * "everyone is off" closure, or a students-away day when no one works during student breaks) it says so in words
 * instead, with no counts (browser test I3). On a students-away day someone works, it counts those who do (design
 * 2026-12-18).
 */
final readonly class StaffTodayHomeCard implements HomeCard, HomeCardNote
{
    public function __construct(private CurrentSchool $school, private SchoolClock $clock, private StaffToday $staffToday, private StaffDayStatuses $statuses) {}

    public function title(): string
    {
        // `(string)` here and below is for the type checker: __() of a key with text is a string (mutants ignored).
        return (string) __('staff_attendance.home.title'); // @pest-mutate-ignore: RemoveStringCast
    }

    public function permission(): string
    {
        return LeavePermission::ATTENDANCE_VIEW;
    }

    public function note(AccessContext $access): ?string
    {
        $today = $this->clock->today();

        return $this->statuses->isSchoolDay($today) || $this->statuses->workingOn($today) !== [] ? null : (string) __('staff_attendance.home.not_a_school_day', ['date' => $today->format('j M')]); // @pest-mutate-ignore: RemoveStringCast
    }

    public function items(AccessContext $access): array
    {
        $url = route('leave.staff_attendance', ['school' => $this->school->require()]);
        $counts = $this->staffToday->on($this->clock->today())->counts();

        $items = [];
        foreach ($counts as $key => $count) {
            $items[] = ['label' => (string) __('staff_attendance.home.'.$key), 'count' => $count, 'url' => $url]; // @pest-mutate-ignore: RemoveStringCast
        }

        return $items;
    }
}

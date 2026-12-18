<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\LeavePermission;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Contracts\HomeCard;
use App\Platform\Ui\Contracts\HomeCardNote;

/**
 * "Staff today" on the school home (plan D1; the spec's "Overview" on the web): how many staff are present, on leave,
 * absent and not marked yet today, each linking to the staff attendance screen. For whoever sees staff days
 * (staff.attendance.view): the principal, the school admin and support. On a day that is not a school day (outside the
 * academic year, a weekend or a holiday) it says so in words instead, with no counts (browser test I3).
 */
final readonly class StaffTodayHomeCard implements HomeCard, HomeCardNote
{
    public function __construct(private CurrentSchool $school, private SchoolClock $clock, private StaffToday $staffToday, private SchoolCalendar $calendar) {}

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

        return $this->calendar->isSchoolDay($today) ? null : (string) __('staff_attendance.home.not_a_school_day', ['date' => $today->format('j M')]); // @pest-mutate-ignore: RemoveStringCast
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

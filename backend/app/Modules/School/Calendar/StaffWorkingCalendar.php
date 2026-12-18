<?php

declare(strict_types=1);

namespace App\Modules\School\Calendar;

use App\Modules\School\Actions\SaveWeekdays;
use App\Modules\School\ClosedFor;
use App\Modules\School\Contracts\StaffCalendar;
use App\Modules\School\Models\SchoolClosure;
use App\Modules\School\Weekday;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * The staff working calendar (StaffCalendar): a day is a staff working day when it is one of the school's weekdays
 * (the `school.weekdays` setting) and inside no closure that is for everyone (first_day to last_day, both included).
 * It reads no academic year and no students-only closure. The weekdays and the closures are read once per instance
 * and school, on the first question, as SchoolDayCalendar does: a fresh instance per resolve sees a closure added
 * since, and a question asked with another school current is answered for that school. Days are compared as Y-m-d
 * text, so a time of day never counts.
 */
final class StaffWorkingCalendar implements StaffCalendar
{
    /** @var array<string, array{weekdays: array<string, int>, closures: array<int, array{string, string}>}> school id => what it reads */
    private array $schools = [];

    public function __construct(private readonly CurrentSchool $current, private readonly Settings $settings) {}

    public function isStaffWorkingDay(CarbonImmutable $date): bool
    {
        $school = $this->loaded();
        $day = $date->toDateString();

        if (! isset($school['weekdays'][Weekday::of($date)->value])) {
            return false;
        }

        foreach ($school['closures'] as [$first, $last]) {
            if ($day >= $first && $day <= $last) {
                return false;
            }
        }

        return true;
    }

    public function staffWorkingDaysBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];
        $last = $to->toDateString();

        for ($day = $from->startOfDay(); $day->toDateString() <= $last; $day = $day->addDay()) {
            if ($this->isStaffWorkingDay($day)) {
                $days[] = $day;
            }
        }

        return $days;
    }

    /** @return array{weekdays: array<string, int>, closures: array<int, array{string, string}>} */
    private function loaded(): array
    {
        $school = $this->current->require();

        return $this->schools[$school->id] ??= [
            'weekdays' => array_flip($this->settings->list(SaveWeekdays::SETTING)),
            'closures' => SchoolClosure::query()->where('closed_for', ClosedFor::Everyone)->get(['first_day', 'last_day'])
                ->map(fn (SchoolClosure $closure): array => [$closure->first_day->toDateString(), $closure->last_day->toDateString()])->all(),
        ];
    }
}

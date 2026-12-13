<?php

declare(strict_types=1);

namespace App\Modules\School\Calendar;

use App\Modules\School\Actions\SaveWeekdays;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClosure;
use App\Modules\School\Weekday;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The school calendar (SchoolCalendar): a day is a school day when it is one of the school's weekdays (the
 * `school.weekdays` setting), inside one of its academic years (starts_on to ends_on, both included) and inside no
 * closure (first_day to last_day, both included). The weekdays, the closures and the years are read once per
 * instance and school, on the first question: the container makes a fresh instance per resolve, so a closure added
 * since is seen by the next resolve, and a question asked with another school current is answered for that school.
 * Days are compared as Y-m-d text, so a time of day never counts.
 */
final class SchoolDayCalendar implements SchoolCalendar
{
    /** How far back previousSchoolDay() looks before giving up: a year and a day (a leap year included). */
    private const int LOOK_BACK_DAYS = 366;

    /** @var array<string, array{weekdays: array<string, true>, years: list<array{string, string}>, closures: list<array{string, string}>}> school id => what it reads */
    private array $schools = [];

    public function __construct(private readonly CurrentSchool $current, private readonly Settings $settings) {}

    public function isSchoolDay(CarbonImmutable $date): bool
    {
        $school = $this->loaded();
        $day = $date->toDateString();

        return isset($school['weekdays'][Weekday::of($date)->value])
            && self::within($day, $school['years'])
            && ! self::within($day, $school['closures']);
    }

    public function countSchoolDays(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return count($this->schoolDaysBetween($from, $to));
    }

    public function schoolDaysBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];
        $last = $to->toDateString();

        for ($day = $from->startOfDay(); $day->toDateString() <= $last; $day = $day->addDay()) {
            if ($this->isSchoolDay($day)) {
                $days[] = $day;
            }
        }

        return $days;
    }

    public function previousSchoolDay(CarbonImmutable $date): ?CarbonImmutable
    {
        $start = $date->startOfDay();

        for ($back = 1; $back <= self::LOOK_BACK_DAYS; $back++) {
            $day = $start->subDays($back);
            if ($this->isSchoolDay($day)) {
                return $day;
            }
        }

        return null;
    }

    public function schoolDaysAgo(CarbonImmutable $date, CarbonImmutable $today): int
    {
        return $this->countSchoolDays($date->addDay(), $today);
    }

    /**
     * The current school's closures that share a day with $from to $to, earliest first: School's own (the calendar
     * screen and API), not part of the contract.
     *
     * @return Collection<int, SchoolClosure>
     */
    public function closuresBetween(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return SchoolClosure::query()
            ->where('first_day', '<=', $to->toDateString())
            ->where('last_day', '>=', $from->toDateString())
            ->orderBy('first_day')->orderBy('id')
            ->get();
    }

    /** @return array{weekdays: array<string, true>, years: list<array{string, string}>, closures: list<array{string, string}>} */
    private function loaded(): array
    {
        $school = $this->current->require();

        return $this->schools[$school->id] ??= [
            'weekdays' => array_fill_keys($this->settings->list(SaveWeekdays::SETTING), true),
            'years' => array_values(AcademicYear::query()->get(['starts_on', 'ends_on'])
                ->map(fn (AcademicYear $year): array => [$year->starts_on->toDateString(), $year->ends_on->toDateString()])->all()),
            'closures' => array_values(SchoolClosure::query()->get(['first_day', 'last_day'])
                ->map(fn (SchoolClosure $closure): array => [$closure->first_day->toDateString(), $closure->last_day->toDateString()])->all()),
        ];
    }

    /** @param  list<array{string, string}>  $ranges */
    private static function within(string $day, array $ranges): bool
    {
        foreach ($ranges as [$first, $last]) {
            if ($day >= $first && $day <= $last) {
                return true;
            }
        }

        return false;
    }
}

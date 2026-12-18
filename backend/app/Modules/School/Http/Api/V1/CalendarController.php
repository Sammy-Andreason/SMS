<?php

declare(strict_types=1);

namespace App\Modules\School\Http\Api\V1;

use App\Modules\School\Actions\SaveWeekdays;
use App\Modules\School\Calendar\SchoolDayCalendar;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The school calendar for the apps: the school's weekdays, and its closures and school days within a range. */
#[Group('School')]
final class CalendarController
{
    /** The longest range one request may ask for, in days between `from` and `to`. */
    public const int MAX_DAYS = 400;

    /**
     * The school calendar between two dates.
     *
     * The school's weekdays, the closures that share a day with `from` to `to` (earliest first), and the school days
     * from `from` to `to`, both included. A closure's `closed_for` says who is off: `everyone`, or `students` (staff
     * who work during student breaks still come in). Either way its days are not school days. Both dates are required, `to` not before `from` and at most 400 days after.
     *
     * @response array{weekdays: list<string>, closures: list<array{id: string, name: string, kind: 'holiday'|'break', closed_for: 'everyone'|'students', first_day: string, last_day: string}>, school_days: list<string>}
     */
    public function show(Request $request, SchoolDayCalendar $calendar, Settings $settings): JsonResponse
    {
        $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.self::latestTo($request->query('from'))],
        ]);
        $from = CarbonImmutable::parse($request->string('from')->value());
        $to = CarbonImmutable::parse($request->string('to')->value());

        return new JsonResponse([
            'weekdays' => $settings->list(SaveWeekdays::SETTING),
            'closures' => $calendar->closuresBetween($from, $to)->map(fn (SchoolClosure $closure): array => [
                'id' => $closure->id,
                'name' => $closure->name,
                'kind' => $closure->kind->value,
                'closed_for' => $closure->closed_for->value,
                'first_day' => $closure->first_day->toDateString(),
                'last_day' => $closure->last_day->toDateString(),
            ])->values()->all(),
            'school_days' => array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $calendar->schoolDaysBetween($from, $to)),
        ]);
    }

    /** The last `to` allowed for $from: MAX_DAYS after it (or a date no `to` passes when $from is not a date). */
    private static function latestTo(mixed $from): string
    {
        return is_string($from) && FieldInput::isDate($from) ? CarbonImmutable::parse($from)->addDays(self::MAX_DAYS)->toDateString() : '0001-01-01';
    }
}

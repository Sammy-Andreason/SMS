<?php

declare(strict_types=1);

namespace App\Modules\Leave\Http\Api\V1\Resources;

use App\Modules\Leave\StaffDaySource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in staff member's attendance for the app (prototype `MyAttendanceTab`): today, every day of the month
 * asked for, and how many of its school days so far were present, on leave, absent and not marked.
 *
 * @phpstan-type Day array{day: CarbonImmutable, school_day: bool, working_day: bool, status: 'present'|'leave'|'absent'|'not_marked'|null, source: StaffDaySource|null, checked_in_at: CarbonImmutable|null}
 *
 * @property array{today: Day, days: list<Day>, counts: array{present: int, leave: int, absent: int, not_marked: int}} $resource
 */
final class MyMonthResource extends JsonResource
{
    /**
     * @return array{today: array{day: string, school_day: bool, working_day: bool, status: 'present'|'leave'|'absent'|'not_marked'|null, source: 'check_in'|'office'|'leave_approval'|null, checked_in_at: string|null}, days: list<array{day: string, school_day: bool, working_day: bool, status: 'present'|'leave'|'absent'|'not_marked'|null}>, counts: array{present: int, leave: int, absent: int, not_marked: int}}
     */
    public function toArray(Request $request): array
    {
        $today = $this->resource['today'];

        return [
            'today' => [
                'day' => $today['day']->toDateString(),
                'school_day' => $today['school_day'],
                'working_day' => $today['working_day'],
                'status' => $today['status'],
                'source' => $today['source']?->value,
                'checked_in_at' => $today['checked_in_at']?->toIso8601ZuluString(),
            ],
            'days' => array_map(fn (array $day): array => [
                'day' => $day['day']->toDateString(),
                'school_day' => $day['school_day'],
                'working_day' => $day['working_day'],
                'status' => $day['status'],
            ], $this->resource['days']),
            'counts' => $this->resource['counts'],
        ];
    }
}

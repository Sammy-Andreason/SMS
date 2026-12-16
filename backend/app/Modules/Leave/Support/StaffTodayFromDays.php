<?php

declare(strict_types=1);

namespace App\Modules\Leave\Support;

use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\Contracts\StaffTodayRow;
use App\Modules\Leave\Contracts\StaffTodayView;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Queries\StaffDayStatuses;
use App\Modules\Leave\StaffDaySource;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffPosition;
use Carbon\CarbonImmutable;

/**
 * StaffToday over StaffDayStatuses::forDay, the one place a day's status is decided (T32): this only sorts its
 * answers into the four lists, by name, and adds each person's name, their position in force on the day, and the
 * approved request that puts them on leave. A person with no status that day (a weekend, a day to come) is in no list.
 * Four queries for the whole board, whatever its size.
 */
final readonly class StaffTodayFromDays implements StaffToday
{
    public function __construct(private StaffDayStatuses $statuses) {}

    public function on(CarbonImmutable $date): StaffTodayView
    {
        $day = $date->startOfDay();
        $statuses = $this->statuses->forDay($day);
        $ids = array_map('strval', array_keys($statuses));

        $people = Staff::query()->whereKey($ids)->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $positions = $this->positionsOn($day, $ids);
        $requestIds = array_values(array_filter(array_column($statuses, 'leave_request_id')));
        $requests = LeaveRequest::query()->with('type')->whereKey($requestIds)->get()->keyBy('id');

        $lists = ['present' => [], 'leave' => [], 'absent' => [], 'not_marked' => []];
        foreach ($people as $person) {
            $status = $statuses[$person->id];
            if ($status['status'] === null) {
                continue;
            }

            $request = $status['leave_request_id'] === null ? null : $requests->get($status['leave_request_id']);
            $lists[$status['status']][] = new StaffTodayRow(
                staffId: $person->id,
                name: $person->name,
                position: $positions[$person->id] ?? null,
                checkedInAt: $status['checked_in_at'],
                markedByOffice: $status['source'] === StaffDaySource::Office,
                leaveTypeName: $request?->type->name,
                leaveUntil: $request?->to_date,
            );
        }

        return new StaffTodayView(present: $lists['present'], onLeave: $lists['leave'], notMarked: $lists['not_marked'], absent: $lists['absent']);
    }

    /**
     * Each of $staffIds' position title in force on $day: the latest dated on or before it.
     *
     * @param  list<string>  $staffIds
     * @return array<string, string>
     */
    private function positionsOn(CarbonImmutable $day, array $staffIds): array
    {
        $titles = [];
        $positions = StaffPosition::query()->whereIn('staff_id', $staffIds)->where('effective_from', '<=', $day->toDateString())
            ->orderBy('effective_from')->get(['staff_id', 'title']);
        foreach ($positions as $position) {
            $titles[$position->staff_id] = $position->title;
        }

        return $titles;
    }
}

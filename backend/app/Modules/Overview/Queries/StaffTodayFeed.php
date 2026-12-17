<?php

declare(strict_types=1);

namespace App\Modules\Overview\Queries;

use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\Contracts\StaffTodayRow;
use Carbon\CarbonImmutable;

/**
 * Today's staff for the principal's app (G2), as Overview's own plain arrays: the one Overview class that reads Part
 * 2's staff board, through Leave\Contracts\StaffToday only (P38). Each list keeps the board's order, by name.
 */
final readonly class StaffTodayFeed
{
    public function __construct(private StaffToday $board) {}

    /**
     * Who is present (with the time they checked in, or the office's mark), on leave (with the leave type and last day,
     * both null for an office mark), not marked yet and marked absent by the office, on $date.
     *
     * @return array{present: list<array{staff_id: string, name: string, position: ?string, checked_in_at: ?CarbonImmutable, marked_by_office: bool}>, on_leave: list<array{staff_id: string, name: string, position: ?string, leave_type: ?string, until: ?CarbonImmutable}>, not_marked: list<array{staff_id: string, name: string, position: ?string}>, absent: list<array{staff_id: string, name: string, position: ?string, marked_by_office: bool}>}
     */
    public function on(CarbonImmutable $date): array
    {
        $view = $this->board->on($date);

        return [
            'present' => array_map(fn (StaffTodayRow $row): array => [...self::who($row), 'checked_in_at' => $row->checkedInAt, 'marked_by_office' => $row->markedByOffice], $view->present),
            'on_leave' => array_map(fn (StaffTodayRow $row): array => [...self::who($row), 'leave_type' => $row->leaveTypeName, 'until' => $row->leaveUntil], $view->onLeave),
            'not_marked' => array_map(self::who(...), $view->notMarked),
            'absent' => array_map(fn (StaffTodayRow $row): array => [...self::who($row), 'marked_by_office' => $row->markedByOffice], $view->absent),
        ];
    }

    /** @return array{staff_id: string, name: string, position: ?string} */
    private static function who(StaffTodayRow $row): array
    {
        return ['staff_id' => $row->staffId, 'name' => $row->name, 'position' => $row->position];
    }
}

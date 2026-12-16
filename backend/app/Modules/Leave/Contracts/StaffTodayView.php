<?php

declare(strict_types=1);

namespace App\Modules\Leave\Contracts;

/**
 * The staff board on one day (StaffToday::on), each list by name. Someone checked in or marked present is present,
 * even on a day of approved leave; else approved leave covering the day, or an office leave mark, is on leave; else an
 * office absent mark is absent; else, on a school day, not marked. `absent` is last and has a default, so part 3's
 * three named lists build it unchanged (T45).
 */
final readonly class StaffTodayView
{
    /**
     * @param  list<StaffTodayRow>  $present
     * @param  list<StaffTodayRow>  $onLeave
     * @param  list<StaffTodayRow>  $notMarked
     * @param  list<StaffTodayRow>  $absent
     */
    public function __construct(public array $present, public array $onLeave, public array $notMarked, public array $absent = []) {}

    /** @return array{present: int, on_leave: int, absent: int, not_marked: int} */
    public function counts(): array
    {
        return ['present' => count($this->present), 'on_leave' => count($this->onLeave), 'absent' => count($this->absent), 'not_marked' => count($this->notMarked)];
    }
}

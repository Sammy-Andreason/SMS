<?php

declare(strict_types=1);

namespace App\Modules\Leave\Contracts;

use Carbon\CarbonImmutable;

/**
 * One staff member on the board (StaffTodayView): their position in force that day (null when none is dated yet);
 * when they checked in (an instant, null when they did not); whether the office marked the day; and, when approved
 * leave puts them on leave, its type and last day (both null for an office leave mark; the type null too when support
 * looks, owner decision D38, so approved leave is told by its last day).
 */
final readonly class StaffTodayRow
{
    public function __construct(
        public string $staffId,
        public string $name,
        public ?string $position,
        public ?CarbonImmutable $checkedInAt,
        public bool $markedByOffice,
        public ?string $leaveTypeName,
        public ?CarbonImmutable $leaveUntil,
    ) {}
}

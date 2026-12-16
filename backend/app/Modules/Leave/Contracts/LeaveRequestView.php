<?php

declare(strict_types=1);

namespace App\Modules\Leave\Contracts;

use Carbon\CarbonImmutable;

/**
 * One leave request as its decider reads it (plan L5; part 3's "Needs from Part 2" item 2): who asks (name, current
 * position), what (type, first and last day, half day, days, reason, when asked), where it stands (status, who decided,
 * when, the note), and the type's balance in its leave year. Days are decimal strings with a decimal only when needed
 * ("1.5", "10"). `entitled` is granted + carried forward + adjusted; `used` is taken; `waiting` the year's waiting days,
 * this request's included while it waits; `leftIfApproved` the balance less this request's days while it waits, else
 * the balance. `alsoOnLeave` names everyone else with a waiting or approved request on any of its days.
 */
final readonly class LeaveRequestView
{
    /**
     * @param  'waiting'|'approved'|'rejected'|'cancelled'  $status
     * @param  list<string>  $alsoOnLeave
     */
    public function __construct(
        public string $id,
        public string $staffId,
        public string $staffName,
        public ?string $position,
        public string $leaveTypeName,
        public CarbonImmutable $firstDay,
        public CarbonImmutable $lastDay,
        public bool $halfDay,
        public string $days,
        public string $reason,
        public CarbonImmutable $askedAt,
        public string $status,
        public ?string $decidedByName,
        public ?CarbonImmutable $decidedAt,
        public ?string $decisionNote,
        public string $entitled,
        public string $used,
        public string $waiting,
        public string $leftIfApproved,
        public array $alsoOnLeave,
    ) {}
}

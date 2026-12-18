<?php

declare(strict_types=1);

namespace App\Modules\Overview\Queries;

use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Leave\Contracts\LeaveRequestView;
use Carbon\CarbonImmutable;

/**
 * Staff leave requests for the principal's app (G3), as Overview's own plain arrays: with DecideLeaveRequest, the only
 * Overview class that reads Part 2's leave approvals, through Leave\Contracts\LeaveApprovals only (P38). Every list is
 * the signed-in user's: what they may decide, never their own; none without leave.request.decide.
 *
 * @phpstan-type LeaveRow array{id: string, staff_id: string, staff_name: string, position: ?string, leave_type: string, first_day: CarbonImmutable, last_day: CarbonImmutable, half_day: bool, days: string, reason: string, asked_at: CarbonImmutable, status: string, decided_by: ?string, decided_at: ?CarbonImmutable, decision_note: ?string, balance: array{entitled: string, used: string, waiting: string, left_if_approved: string}, also_on_leave: list<string>}
 */
final readonly class LeaveRequestFeed
{
    public function __construct(private LeaveApprovals $approvals) {}

    /**
     * The waiting requests, the oldest first day first.
     *
     * @return list<LeaveRow>
     */
    public function waiting(): array
    {
        return array_map(self::row(...), $this->approvals->waiting());
    }

    /**
     * The last $limit decided requests, the newest decision first.
     *
     * @return list<LeaveRow>
     */
    public function decided(int $limit): array
    {
        return array_map(self::row(...), $this->approvals->decided($limit));
    }

    /**
     * The request $requestId of this school, or null (none here, not a uuid, or no leave.request.decide).
     *
     * @return LeaveRow|null
     */
    public function find(string $requestId): ?array
    {
        $view = $this->approvals->find($requestId);

        return $view === null ? null : self::row($view);
    }

    /** How many requests wait for the signed-in user's decision. */
    public function waitingCount(): int
    {
        return count($this->approvals->waiting());
    }

    /** The approvals inbox queue the waiting requests are also counted in, left out of the app's other queues. */
    public function queueKey(): ?string
    {
        return $this->approvals->queueKey();
    }

    /**
     * $view as Overview's row: the days and balance figures as Part 2's decimal strings ("1.5", "10").
     *
     * @return LeaveRow
     */
    public static function row(LeaveRequestView $view): array
    {
        return [
            'id' => $view->id,
            'staff_id' => $view->staffId,
            'staff_name' => $view->staffName,
            'position' => $view->position,
            'leave_type' => $view->leaveTypeName,
            'first_day' => $view->firstDay,
            'last_day' => $view->lastDay,
            'half_day' => $view->halfDay,
            'days' => $view->days,
            'reason' => $view->reason,
            'asked_at' => $view->askedAt,
            'status' => $view->status,
            'decided_by' => $view->decidedByName,
            'decided_at' => $view->decidedAt,
            'decision_note' => $view->decisionNote,
            'balance' => [
                'entitled' => $view->entitled,
                'used' => $view->used,
                'waiting' => $view->waiting,
                'left_if_approved' => $view->leftIfApproved,
            ],
            'also_on_leave' => $view->alsoOnLeave,
        ];
    }
}

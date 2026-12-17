<?php

declare(strict_types=1);

namespace App\Modules\Overview\Queries;

use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Approvals\Contracts\ApprovalQueue;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\Models\School;

/**
 * What waits for the caller's decision in the app (G1, G3; P133): the approvals inbox's queues, each decided on its web
 * page, less Part 2's leave queue, whose requests the app decides itself and counts as `leave_requests`. The approvals
 * answer and today's `approvals_waiting` both read it, so the figure is the queues' counts and the waiting leave, each
 * counted once.
 */
final readonly class ApprovalsWaiting
{
    public function __construct(private ApprovalQueues $queues, private LeaveRequestFeed $leave) {}

    /**
     * Each queue $access may decide, of a module that is on, with how many wait in it and its web page in $school; a
     * queue whose count failed this request is left out (ApprovalQueues reports it).
     *
     * @return list<array{key: string, label: string, count: int, web_url: string}>
     */
    public function queues(AccessContext $access, School $school): array
    {
        $leaveKey = $this->leave->queueKey();
        $out = [];

        foreach ($this->queues->for($access) as $queue) {
            $count = $queue->key() === $leaveKey ? null : $this->queues->count($access, $queue);
            if ($count !== null) {
                $out[] = ['key' => $queue->key(), 'label' => $queue->label(), 'count' => $count, 'web_url' => route($queue->url(), ['school' => $school])];
            }
        }

        return $out;
    }

    /**
     * How many leave requests wait for $access's decision: Part 2's leave queue's one count query (the same requests
     * LeaveRequestFeed::waiting() lists), or the feed's own count when that queue is not theirs to open (G3 review
     * Minor 1). A count that failed answers 0: ApprovalQueues reported it, and the same query is not run again
     * another way (Phase G review M1).
     */
    public function leaveWaiting(AccessContext $access): int
    {
        $leaveKey = $this->leave->queueKey();
        $queue = collect($this->queues->for($access))->first(fn (ApprovalQueue $queue): bool => $queue->key() === $leaveKey);
        if ($queue === null) {
            return $this->leave->waitingCount();
        }

        return $this->queues->count($access, $queue) ?? 0;
    }

    /** Everything waiting for $access: every queue's count and the waiting leave requests. */
    public function total(AccessContext $access, School $school): int
    {
        return array_sum(array_column($this->queues($access, $school), 'count')) + $this->leaveWaiting($access);
    }
}

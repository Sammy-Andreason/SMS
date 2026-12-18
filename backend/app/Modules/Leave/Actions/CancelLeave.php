<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * A staff member takes back their own leave request while it waits (plan L4; T30: approved leave is never cancelled).
 * Another person's request is 404, as if it did not exist. In one transaction: the staff row lock first, then the
 * request re-read FOR UPDATE, the same order as AskLeave and ApproveLeave (T52), so a cancel and an approval take
 * turns and the second finds the request no longer waiting (409 leave.request.not_waiting). A request whose leave year
 * has closed since (T19) held its days back there; cancelled, they lapse in that year.
 */
final readonly class CancelLeave
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private LeaveLedgerWriter $writer,
        private LeavePolicies $policies,
    ) {}

    /**
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 leave.request.not_waiting
     */
    public function handle(LeaveRequest $request): void
    {
        $this->current->require();
        $staffId = AccessContext::require(LeavePermission::REQUEST_CREATE)->staffId;
        if ($staffId === null || $request->staff_id !== $staffId) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        Transactions::run(function () use ($request, $staffId): void {
            $this->writer->lock($staffId);
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status !== LeaveRequestStatus::Waiting) {
                throw new Problem(409, ProblemCodes::LEAVE_REQUEST_NOT_WAITING);
            }

            $locked->forceFill(['status' => LeaveRequestStatus::Cancelled, 'cancelled_at' => $this->clock->now()])->save();

            if ($this->policies->isClosedFor($locked->staff_id, $locked->leave_type_id, $locked->leave_year)) {
                $this->writer->lapseRequest($locked);
            }
        });
    }
}

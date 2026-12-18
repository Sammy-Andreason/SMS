<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\Actions\Concerns\DecidesLeave;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Http\Problem;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * Turns down a waiting leave request (plan L5, T27, T28; the prototype's decideLeave), with a reason the staff member
 * reads (required, at most 500 characters: FieldError on `note`, leave.request.reason_required): by a holder of
 * leave.request.decide who is not the staff member asking (as ApproveLeave). In one transaction, holding the staff
 * member's row and then the request FOR UPDATE: only a waiting request (409 leave.request.not_waiting); the decision;
 * and when its leave year has closed since it was asked (T19), the days held back there lapse there, so that year ends
 * at 0. The balance is otherwise unchanged. Then the staff member is told.
 */
final readonly class RejectLeave
{
    use DecidesLeave;

    /** The longest reason. */
    public const int REASON_MAX = 500;

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private ApprovalGuard $guard,
        private LeaveLedgerWriter $writer,
        private LeavePolicies $policies,
        private Audiences $audiences,
        private Notifier $notifier,
    ) {}

    /**
     * @throws Problem 403 leave.request.not_yours_to_decide
     * @throws Problem 409 leave.request.not_waiting
     * @throws FieldError on `note`, blank or longer than 500 characters
     */
    public function handle(LeaveRequest $request, string $reason): void
    {
        $this->current->require();
        $access = AccessContext::requireUser();
        self::assertMayDecide($this->guard, $request, $access);
        $reason = FieldInput::requiredText($reason, new FieldError('note', 'leave.request.reason_required'), self::REASON_MAX);

        Transactions::run(function () use ($request, $reason, $access): void {
            $locked = self::lockWaiting($this->writer, $request);
            self::record($locked, ApprovalDecision::Rejected, $reason, $access->userId, $this->clock->now());

            $lapsed = $this->policies->isClosedFor($locked->staff_id, $locked->leave_type_id, $locked->leave_year);
            if ($lapsed) {
                $this->writer->lapseRequest($locked);
            }

            self::tell($this->audiences, $this->notifier, $locked, $access->userId, $lapsed);
        });
    }
}

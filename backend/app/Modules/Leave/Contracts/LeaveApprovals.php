<?php

declare(strict_types=1);

namespace App\Modules\Leave\Contracts;

use App\Modules\Leave\Actions\ApproveLeave;
use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;

/**
 * The leave requests to decide, for part 3's principal routes (plan L5, N12; part 3's "Needs from Part 2" item 2): in
 * the current school, for the signed-in user. Bound in LeaveServiceProvider.
 */
interface LeaveApprovals
{
    /** The longest note decide() takes, approve or reject: ApproveLeave's and RejectLeave's own limit (P142). */
    public const int NOTE_MAX = ApproveLeave::NOTE_MAX;

    /**
     * The waiting requests the signed-in user may decide, never their own, the oldest first day first; none without
     * leave.request.decide.
     *
     * @return list<LeaveRequestView>
     */
    public function waiting(): array;

    /**
     * The decided requests (approved or rejected) of others, the newest decision first, at most $limit.
     *
     * @return list<LeaveRequestView>
     */
    public function decided(int $limit): array;

    /** The request $requestId of this school, or null when there is none (another school's, or not a uuid). */
    public function find(string $requestId): ?LeaveRequestView;

    /**
     * Approves ($approve) or rejects $requestId with $note, through ApproveLeave or RejectLeave (their checks, refusals
     * and problem codes, the ledger, today's mark, the staff member told); the request as it now stands.
     *
     * @throws Problem 404 resource.not_found when there is no such request here
     * @throws Problem 403 leave.request.not_yours_to_decide
     * @throws Problem 409 leave.request.not_waiting or leave.request.over_balance
     * @throws FieldError on `note`: a reject with none (leave.request.reason_required), or one too long
     */
    public function decide(string $requestId, bool $approve, ?string $note): LeaveRequestView;

    /** The approvals inbox queue the waiting requests are counted in: `leave.requests`. */
    public function queueKey(): ?string;
}

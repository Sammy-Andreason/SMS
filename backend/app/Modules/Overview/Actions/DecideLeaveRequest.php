<?php

declare(strict_types=1);

namespace App\Modules\Overview\Actions;

use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Overview\Queries\LeaveRequestFeed;
use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;

/**
 * The principal approves or rejects a staff member's leave in the app (G3): one call of Part 2's LeaveApprovals::decide,
 * which runs Part 2's own ApproveLeave or RejectLeave (the permission and single-approver checks, its locks, the balance
 * ledger, today's mark and telling the staff member). Nothing is checked, locked or caught here, so there is one decide
 * path and every Part 2 refusal reaches the app with its own code (P38).
 *
 * @phpstan-import-type LeaveRow from LeaveRequestFeed
 */
final readonly class DecideLeaveRequest
{
    /** The longest note, Part 2's own (P142): named here so Overview's Http need not name Leave (P38). */
    public const int NOTE_MAX = LeaveApprovals::NOTE_MAX;

    /** The shortest reason a reject takes in the app (the prototype's reject sheet). */
    public const int REJECT_NOTE_MIN = 3;

    public function __construct(private LeaveApprovals $approvals) {}

    /**
     * Approves ($approve) or rejects $requestId with $note; the request as it now stands, as LeaveRequestFeed maps it.
     *
     * @return LeaveRow
     *
     * @throws Problem 404 resource.not_found
     * @throws Problem 403 leave.request.not_yours_to_decide
     * @throws Problem 409 leave.request.not_waiting or leave.request.over_balance
     * @throws FieldError on `note`
     */
    public function handle(string $requestId, bool $approve, ?string $note): array
    {
        return LeaveRequestFeed::row($this->approvals->decide($requestId, $approve, $note));
    }
}

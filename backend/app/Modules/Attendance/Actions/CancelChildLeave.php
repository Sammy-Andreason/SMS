<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Actions;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\LeaveStatus;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\ChildGuardians;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use Illuminate\Support\Facades\DB;

/**
 * A guardian takes back a child's leave while it is still waiting (S34): the one who asked or any other current
 * guardian of the child. Answered or cancelled already: 409 child_leave.not_waiting. The roll-call taker is not told
 * (the request leaves their queue, S195); the audit log keeps who cancelled.
 */
final readonly class CancelChildLeave
{
    public function __construct(private ChildGuardians $guardians) {}

    /**
     * @throws Problem 404 resource.not_found
     * @throws Problem 409 child_leave.not_waiting
     */
    public function handle(ChildLeaveRequest $request): void
    {
        $access = AccessContext::require(AttendancePermission::CHILD_LEAVE_REQUEST);
        $this->guardians->require($access, Student::query()->findOrFail($request->student_id));

        DB::transaction(function () use ($request): void {
            $locked = ChildLeaveRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status !== LeaveStatus::Waiting) {
                throw new Problem(409, ProblemCodes::CHILD_LEAVE_NOT_WAITING);
            }

            $locked->status = LeaveStatus::Cancelled;
            $locked->save();
        });
    }
}

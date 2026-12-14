<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Actions;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\LeaveStatus;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\RollCallTaker;
use App\Modules\Attendance\Sync\ApplyAcceptedLeave;
use App\Modules\Attendance\Sync\ApplyMark;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Sync\SyncCounter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The roll-call taker accepts or declines a child's leave, with an optional note (S34): the taker of the request's
 * section on its first day (RollCallTaker), or anyone holding attendance.roll_call.any (the principal); either way a
 * staff member, who is named on the answer. Only a waiting request (409 child_leave.not_waiting); anyone else 403
 * child_leave.not_yours_to_answer. The family is told (inbox, push, email). A morning roll call made later takes an
 * accepted leave as its default mark (ChildLeaveDays); on one already saved, the child's absent mark becomes leave
 * (ApplyAcceptedLeave, S240). The transaction locks the attendance counter first, as a sync push does, so a push
 * making that day's roll call and the acceptance never miss each other.
 */
final readonly class AnswerChildLeave
{
    /** The longest note. */
    public const int NOTE_MAX = 500;

    public function __construct(
        private SyncCounter $counter,
        private ApplyAcceptedLeave $leave,
        private RollCallTaker $rollCall,
        private Audiences $audiences,
        private Notifier $notifier,
    ) {}

    /**
     * @throws Problem 403 child_leave.not_yours_to_answer
     * @throws Problem 409 child_leave.not_waiting
     */
    public function handle(ChildLeaveRequest $request, bool $accept, ?string $note): void
    {
        $access = AccessContext::require(AttendancePermission::CHILD_LEAVE_DECIDE);
        $staffId = $access->staffId ?? throw new Problem(403, ProblemCodes::CHILD_LEAVE_NOT_YOURS_TO_ANSWER);
        $note = trim((string) $note);

        DB::transaction(function () use ($request, $accept, $note, $access, $staffId): void {
            $this->counter->lock(ApplyMark::STREAM);
            $locked = ChildLeaveRequest::query()->lockForUpdate()->findOrFail($request->id);
            $section = Section::query()->with('schoolClass')->findOrFail($locked->section_id);
            $firstDay = CarbonImmutable::instance($locked->first_day);
            if (! $access->can(AttendancePermission::ROLL_CALL_ANY) && $this->rollCall->forSection($section, $firstDay) !== $staffId) {
                throw new Problem(403, ProblemCodes::CHILD_LEAVE_NOT_YOURS_TO_ANSWER);
            }
            if ($locked->status !== LeaveStatus::Waiting) {
                throw new Problem(409, ProblemCodes::CHILD_LEAVE_NOT_WAITING);
            }

            $locked->status = $accept ? LeaveStatus::Accepted : LeaveStatus::Declined;
            $locked->answered_by_staff_id = $staffId;
            $locked->answered_at = now();
            $locked->answer_note = $note === '' ? null : $note;
            $locked->save();

            if ($accept) {
                $this->leave->handle($locked, $staffId);
            }
            $this->tell($locked, Staff::query()->findOrFail($staffId)->name);
        });
    }

    /** Tells the child's family (Audiences::familyOf): a guardian reads the child's name, the student "your". */
    private function tell(ChildLeaveRequest $request, string $by): void
    {
        $student = Student::query()->findOrFail($request->student_id);
        $word = $request->status === LeaveStatus::Accepted ? 'accepted' : 'declined';
        $key = 'attendance.notice.child_leave_answered';
        $dates = $request->days();

        foreach ($this->audiences->familyOf($student->id) as $to) {
            [$title, $body] = $to->kind === SubjectKind::Student->value
                ? [__("{$key}.self.{$word}.title"), __("{$key}.self.{$word}.body", ['dates' => $dates, 'by' => $by])]
                : [__("{$key}.{$word}.title", ['name' => $student->first_name]), __("{$key}.{$word}.body", ['by' => $by, 'name' => $student->fullName(), 'dates' => $dates])];

            $this->notifier->notify('attendance.child_leave_answered', $to, new AppNotice($title, $body, 'attendance.child_leave', $request->id, $student->id, __("{$key}.subject")));
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Actions;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\ReviewDecision;
use App\Modules\Attendance\Sync\ApplyMark;
use App\Modules\Attendance\Sync\ConflictRule;
use App\Modules\Attendance\Sync\IncomingEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Sync\SyncCounter;
use Illuminate\Support\Facades\DB;

/**
 * The office decides a held mark event (S53; attendance.review.decide, the principal's and the school admin's). It
 * locks the attendance counter first, as a sync push does, so it never races one. Accepted: the event is weighed
 * against the mark's current winner by the conflict rule, the hold ignored, and becomes the mark only if it is still
 * the latest recorded (S24), through ApplyMark like a pushed event (S52); otherwise "a later mark already stands" and
 * the mark is left. Declined: the mark is left. Either way the three review columns are set, once; the event's own
 * outcome and pointers stay as received (the log is frozen, S21), so an accepted winner names no replaced event: the
 * mark's winning event says it. A decision never sends an absence alert (no AttendanceBatchApplied). A decided event,
 * or one never held, is refused with attendance.held_event_decided.
 */
final readonly class DecideHeldEvent
{
    public function __construct(private SyncCounter $counter, private ApplyMark $apply) {}

    /** @throws Problem 409 attendance.held_event_decided */
    public function handle(AttendanceMarkEvent $event, ReviewDecision $decision): void
    {
        $access = AccessContext::require(AttendancePermission::REVIEW_DECIDE);

        DB::transaction(function () use ($event, $decision, $access): void {
            $this->counter->lock(ApplyMark::STREAM);
            $held = AttendanceMarkEvent::query()->lockForUpdate()->findOrFail($event->id);
            if ($held->outcome !== EventOutcome::HeldForReview || $held->review_decision !== null) {
                throw new Problem(409, ProblemCodes::ATTENDANCE_HELD_EVENT_DECIDED);
            }

            if ($decision === ReviewDecision::Accepted) {
                $mark = AttendanceMark::query()->where('session_id', $held->session_id)->where('enrolment_id', $held->enrolment_id)->first()
                    ?? new AttendanceMark(['session_id' => $held->session_id, 'enrolment_id' => $held->enrolment_id]);
                $winner = $mark->winning_event_id === null ? null : IncomingEvent::of(AttendanceMarkEvent::query()->findOrFail($mark->winning_event_id));

                if (ConflictRule::beats(IncomingEvent::of($held), $winner)) {
                    $this->apply->handle($mark, $held);
                }
            }

            $held->review_decision = $decision;
            $held->reviewed_by_user_id = $access->userId;
            $held->reviewed_at = now();
            $held->save();
        });
    }
}

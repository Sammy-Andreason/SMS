<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\FinalisedMonths;
use App\Modules\Attendance\SessionKind;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Platform\Database\Transactions;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * An accepted child leave reaches a roll call already saved (S240): each of the child's morning marks on a day of the
 * leave up to today that stands `absent` becomes `leave`, so the register agrees with the pull's prefill. Through a
 * mark event the server makes itself (SERVER_DEVICE, recorded by the staff member who accepted, at the time of
 * accepting) and ApplyMark, so the change is in the event log and the conflict rule still weighs it: a phone's mark
 * recorded later wins over it, an older one loses. A day the conflict rule would hold (past the review window, or in
 * a finalised month) is left for the office as it is. A present or left-early mark is left: the child was there.
 * No AttendanceBatchApplied: the family has just been told the leave was accepted, and an absence alert still
 * waiting reads the mark before it is sent. The caller holds the attendance counter locked, in its transaction.
 */
final readonly class ApplyAcceptedLeave
{
    /** The device id of a mark event no phone sent. */
    public const string SERVER_DEVICE = '00000000-0000-0000-0000-000000000000';

    private const string REVIEW_WINDOW = 'attendance.review_window_school_days';

    public function __construct(
        private ApplyMark $apply,
        private SchoolCalendar $calendar,
        private Settings $settings,
        private SchoolClock $clock,
        private FinalisedMonths $finalised,
    ) {}

    public function handle(ChildLeaveRequest $request, string $staffId): void
    {
        Transactions::requireTransaction('ApplyAcceptedLeave::handle()');

        $now = $this->clock->now();
        $today = $this->clock->today();
        $last = min($request->last_day->toDateString(), $today->toDateString());

        $marks = AttendanceMark::query()
            ->where('status', MarkStatus::Absent)
            ->whereIn('enrolment_id', Enrolment::query()->select('id')->where('student_id', $request->student_id))
            ->whereHas('session', fn (Builder $session): Builder => $session
                ->where('kind', SessionKind::Morning)
                ->whereBetween('attendance_date', [$request->first_day->toDateString(), $last]))
            ->with('session')
            ->get();

        foreach ($marks as $mark) {
            /** @var AttendanceSession $session */
            $session = $mark->session;
            $date = CarbonImmutable::instance($session->attendance_date);
            if (ConflictRule::mustHold($this->calendar->schoolDaysAgo($date, $today), $this->settings->int(self::REVIEW_WINDOW), $this->finalised->contains($date))) {
                continue;
            }

            $current = IncomingEvent::standing($mark);
            $leave = new IncomingEvent((string) Str::uuid7(), $mark->session_id, $mark->enrolment_id, MarkStatus::Leave, null, $now, $now, $now, $now);
            if (! ConflictRule::beats($leave, $current)) {
                continue;
            }

            $event = new AttendanceMarkEvent([
                'id' => $leave->id,
                'session_id' => $leave->sessionId,
                'enrolment_id' => $leave->enrolmentId,
                'status' => $leave->status,
                'left_at_period' => null,
                'recorded_by_staff_id' => $staffId,
                'device_id' => self::SERVER_DEVICE,
                'recorded_at_device' => $now,
                'device_sent_at' => $now,
                'received_at' => $now,
                'effective_recorded_at' => $now,
                'outcome' => EventOutcome::Applied,
                'replaced_event_id' => $current?->id,
            ]);
            $event->save();
            $this->apply->handle($mark, $event);
        }
    }
}

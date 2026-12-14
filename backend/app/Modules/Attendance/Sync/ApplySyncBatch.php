<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\AttendanceSetting;
use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\Http\Api\V1\Resources\SyncPushResult;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\ChildLeaveDays;
use App\Modules\Attendance\Queries\FinalisedMonths;
use App\Modules\Attendance\Queries\RollCallTaker;
use App\Modules\Attendance\Queries\Rosters;
use App\Modules\Attendance\RejectionCode;
use App\Modules\Attendance\SessionKind;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\Section;
use App\Modules\School\Models\Subject;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Settings\Settings;
use App\Platform\Sync\SyncCounter;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * A sync push (ARCH 6.3, with S20 to S28 and S52 to S57), in one transaction that first locks the school's attendance
 * counter, so pushes, and held-event decisions, of one school queue behind each other: two phones making the same
 * session meet one row, and a mark is never weighed against a winner that is about to change.
 *
 * 1. Each session: found by its natural key (section, date, kind, period), it is canonical and the answer maps the
 *    phone's id to it; else made with the phone's id when the caller may take it (the same checks as an event's) and
 *    its month is not finalised (else its events answer month_finalised, S260). A morning one gets a mark for every
 *    student on the roster (S20): `present` through ApplyMark::defaults (S52), with no event; `leave`, for a student
 *    on an accepted child leave that day (ChildLeaveDays), through the server's event at the time the leave was
 *    accepted (ApplyAcceptedLeave::serverEvent, M2). Its head count leaves the students on leave out.
 * 2. Each event, in order: an id already stored is answered with its stored outcome and changes nothing (S57). Else
 *    refused with a RejectionCode, nothing stored; else stored with its effective time and its outcome decided first
 *    (the log is frozen once written, S21): held (ConflictRule::mustHold: past the review window, unless its session
 *    was made in this push, S160; or in a finalised month, on a session made before it was finalised), applied (ApplyMark::handle, pointing at the
 *    winner it replaced) or superseded (pointing at the winner).
 * 3. Each answer carries its mark as the batch left it, so the same batch sent again answers the same.
 * 4. After the commit, AttendanceBatchApplied with the applied event ids (none dispatched when none applied).
 *
 * An event or session id another school holds (only a forged one could) fails the whole push with 409
 * resource.id_conflict, nothing kept.
 */
final class ApplySyncBatch
{
    /** @var array<string, ?string> "section|date" => the roll-call taker, for this push */
    private array $takers = [];

    /** @var array<string, ?Section> section id => the section, for this push */
    private array $sections = [];

    /** @var array<string, AttendanceSession> the sessions this push made, by id */
    private array $made = [];

    /** @var array<string, bool> "Y-m" => whether that month is finalised, for this push (B7-m1) */
    private array $finalisedMonths = [];

    public function __construct(
        private readonly SyncCounter $counter,
        private readonly ApplyMark $apply,
        private readonly RollCallTaker $rollCall,
        private readonly Rosters $rosters,
        private readonly SchoolCalendar $calendar,
        private readonly Settings $settings,
        private readonly SchoolClock $clock,
        private readonly FinalisedMonths $finalised,
        private readonly ChildLeaveDays $leave,
    ) {}

    public function handle(SyncBatch $batch): SyncPushResult
    {
        $access = AccessContext::require(AttendancePermission::SYNC);
        // A session and an event name the staff member who took them; a caller with no staff record takes none.
        $staffId = $access->staffId ?? throw new AuthorizationException;
        $this->takers = [];
        $this->sections = [];
        $this->made = [];
        $this->finalisedMonths = [];
        $receivedAt = $this->clock->now();
        $today = $this->clock->today();

        try {
            return DB::transaction(function () use ($batch, $access, $staffId, $receivedAt, $today): SyncPushResult {
                $this->counter->lock(ApplyMark::STREAM);

                // Every session the push touched is recounted once, at its end (ApplyMark::batch).
                return $this->apply->batch(fn (): SyncPushResult => $this->steps($batch, $access, $staffId, $receivedAt, $today));
            });
        } catch (UniqueConstraintViolationException $e) {
            if (in_array($e->index, ['attendance_mark_events_pkey', 'attendance_sessions_pkey'], true)) {
                throw new Problem(409, ProblemCodes::RESOURCE_ID_CONFLICT);
            }

            throw $e;
        }
    }

    /** Steps 1 to 4, under the counter's lock. */
    private function steps(SyncBatch $batch, AccessContext $access, string $staffId, CarbonImmutable $receivedAt, CarbonImmutable $today): SyncPushResult
    {
        /** @var array<string, AttendanceSession|RejectionCode> $sessions the phone's session id => what it became */
        $sessions = [];
        $sessionAnswers = [];
        foreach ($batch->sessions as $input) {
            $sessions[$input['id']] ??= $this->session($input, $access, $staffId, $receivedAt, $today);
            $made = $sessions[$input['id']];
            $sessionAnswers[] = ['client_id' => $input['id'], 'id' => $made instanceof AttendanceSession ? $made->id : null];
        }

        $stored = [];
        foreach (AttendanceMarkEvent::query()->whereIn('id', array_column($batch->events, 'id'))->get() as $event) {
            $stored[$event->id] = $event;
        }
        $answers = [];
        $applied = [];
        foreach ($batch->events as $input) {
            $answer = $this->event($input, $batch, $sessions, $stored, $access, $staffId, $receivedAt, $today);
            if ($answer['applied']) {
                $applied[] = $input['id'];
            }
            $answers[] = $answer;
        }

        if ($applied !== []) {
            AttendanceBatchApplied::dispatch($applied);
        }

        return new SyncPushResult([
            'sessions' => $sessionAnswers,
            'events' => $this->withMarks($answers),
            'cursor' => (string) $this->counter->lock(ApplyMark::STREAM),
        ]);
    }

    /**
     * Step 1 for one session: the stored one of its natural key, or a new one, or why it was not made.
     *
     * @param  array{id: string, section_id: string, date: string, kind: string, period_no: int|null, subject_id: string|null}  $input
     */
    private function session(array $input, AccessContext $access, string $staffId, CarbonImmutable $receivedAt, CarbonImmutable $today): AttendanceSession|RejectionCode
    {
        $kind = SessionKind::from($input['kind']);
        $date = self::date($input['date']);

        $existing = AttendanceSession::query()
            ->where('section_id', $input['section_id'])
            ->where('attendance_date', $date->toDateString())
            ->where('kind', $kind)
            ->when($input['period_no'] === null, fn (Builder $q) => $q->whereNull('period_no'), fn (Builder $q) => $q->where('period_no', $input['period_no']))
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        $section = Section::query()->whereKey($input['section_id'])->currentActive()->first();
        if ($section === null
            || ($input['subject_id'] !== null && ! Subject::query()->whereKey($input['subject_id'])->exists())
            // The phone's id already names another session here.
            || AttendanceSession::query()->whereKey($input['id'])->exists()) {
            return RejectionCode::UnknownSession;
        }

        $refusal = $this->refusal($section, $date, $kind, $access, $today);
        if ($refusal !== null) {
            return $refusal;
        }
        // A finalised month is left exactly as finalised: no session, so no default marks nobody recorded (S260).
        if ($this->isFinalised($date)) {
            return RejectionCode::MonthFinalised;
        }

        $roster = $this->rosters->forSection($section, $date);
        // A morning roll call holds a mark for everyone on the roster; a period holds only its exceptions (ARCH 6.1).
        // A student on an accepted child leave that day starts on leave (S20, S34).
        $onLeave = $kind === SessionKind::Morning ? $this->leave->acceptedRequestsOn($section->id, $date) : [];
        /** @var array<string, ChildLeaveRequest> $leaves enrolment id => its accepted leave that day */
        $leaves = [];
        $present = [];
        foreach ($roster as $enrolment) {
            if (isset($onLeave[$enrolment->student_id])) {
                $leaves[$enrolment->id] = $onLeave[$enrolment->student_id];
            } else {
                $present[] = $enrolment->id;
            }
        }

        $session = new AttendanceSession([
            'id' => $input['id'],
            'academic_year_id' => $section->academic_year_id,
            'section_id' => $section->id,
            'attendance_date' => $date->toDateString(),
            'kind' => $kind,
            'period_no' => $input['period_no'],
            'subject_id' => $input['subject_id'],
            'taken_by_staff_id' => $staffId,
            'roster_count' => $roster->count(),
            // Recounted with its marks at the batch's end (ApplyMark::batch), when a morning's leave marks are out of it.
            'present_count' => $roster->count(),
            'completed_at' => $receivedAt,
        ]);
        $session->save();
        $this->made[$session->id] = $session;

        if ($kind === SessionKind::Morning) {
            $marks = [];
            foreach ($present as $enrolmentId) {
                // No period and no winning event: a default mark has neither (ApplyMark::defaults).
                $marks[] = new AttendanceMark([
                    'session_id' => $session->id, 'enrolment_id' => $enrolmentId, 'status' => MarkStatus::Present,
                ]);
            }
            $this->apply->defaults($session, $marks);

            // A leave mark is the server's event at the time the leave was accepted, as on a saved roll call (S240), so
            // a phone's mark is weighed against that time whichever came first to the server (M2).
            foreach ($leaves as $enrolmentId => $request) {
                $event = ApplyAcceptedLeave::serverEvent(
                    (string) Str::uuid7(), $session->id, $enrolmentId, $request->answered_by_staff_id ?? $staffId,
                    CarbonImmutable::instance($request->answered_at ?? $receivedAt), null,
                );
                $event->save();
                $this->apply->handle(ApplyMark::markFor($session->id, $enrolmentId), $event);
            }
        }

        return $session;
    }

    /**
     * Step 2 for one event: its answer, the mark still to fill in (withMarks).
     *
     * @param  array{id: string, session_id: string, enrolment_id: string, status: string, left_at_period: int|null, recorded_at_device: CarbonImmutable}  $input
     * @param  array<string, AttendanceSession|RejectionCode>  $sessions
     * @param  array<string, AttendanceMarkEvent>  $stored  the batch's event ids already stored, kept up to date
     * @return array{id: string, outcome: string, code: string|null, applied: bool, mark: array{string, string}|null}
     */
    private function event(array $input, SyncBatch $batch, array $sessions, array &$stored, AccessContext $access, string $staffId, CarbonImmutable $receivedAt, CarbonImmutable $today): array
    {
        $id = $input['id'];
        if (isset($stored[$id])) {
            $event = $stored[$id];

            return ['id' => $id, 'outcome' => $event->outcome->value, 'code' => null, 'applied' => false, 'mark' => [$event->session_id, $event->enrolment_id]];
        }

        $session = $sessions[$input['session_id']] ?? AttendanceSession::query()->find($input['session_id']) ?? RejectionCode::UnknownSession;
        $refusal = $session instanceof RejectionCode ? $session : $this->eventRefusal($session, $input, $access, $today);
        if ($refusal !== null) {
            return ['id' => $id, 'outcome' => 'rejected', 'code' => $refusal->value, 'applied' => false, 'mark' => null];
        }
        /** @var AttendanceSession $session */
        $incoming = new IncomingEvent(
            $id,
            $session->id,
            $input['enrolment_id'],
            MarkStatus::from($input['status']),
            $input['left_at_period'],
            $input['recorded_at_device'],
            $batch->deviceSentAt,
            $receivedAt,
            ConflictRule::effective($input['recorded_at_device'], $batch->deviceSentAt, $receivedAt),
        );

        $mark = ApplyMark::markFor($session->id, $incoming->enrolmentId);
        $current = IncomingEvent::standing($mark);
        $date = CarbonImmutable::instance($session->attendance_date);
        // A first roll call (its session made in this push) rewrites nothing, so it is not late: only a finalised
        // month holds it (S160). An event on a session that was there before is late past the review window.
        $held = $this->isFinalised($date)
            || (! isset($this->made[$session->id])
                && ConflictRule::mustHold($this->calendar->schoolDaysAgo($date, $today), $this->settings->int(AttendanceSetting::REVIEW_WINDOW), false));
        $verdict = ConflictRule::verdict($incoming, $current, $held);
        // None when the mark has no winning event yet: a default mark.
        $standingId = $current?->id;

        $event = new AttendanceMarkEvent([
            'id' => $id,
            'session_id' => $session->id,
            'enrolment_id' => $incoming->enrolmentId,
            'status' => $incoming->status,
            'left_at_period' => $incoming->leftAtPeriod,
            'recorded_by_staff_id' => $staffId,
            'device_id' => $batch->deviceId,
            'recorded_at_device' => $incoming->recordedAtDevice,
            'device_sent_at' => $incoming->deviceSentAt,
            'received_at' => $incoming->receivedAt,
            'effective_recorded_at' => $incoming->effective,
            'outcome' => $verdict->outcome(),
            'replaced_event_id' => $verdict === Verdict::Applied ? $standingId : null,
            'superseded_by_event_id' => $verdict === Verdict::Superseded ? $standingId : null,
        ]);
        $event->save();
        $stored[$id] = $event;

        if ($verdict === Verdict::Applied) {
            $this->apply->handle($mark, $event);
        }

        return ['id' => $id, 'outcome' => $event->outcome->value, 'code' => null, 'applied' => $verdict === Verdict::Applied, 'mark' => [$session->id, $incoming->enrolmentId]];
    }

    /**
     * Why an event on $session is refused, or null: the session's own checks first, then its status, then whether the
     * student is placed in the section that day.
     *
     * @param  array{enrolment_id: string, status: string, left_at_period: int|null}  $input
     */
    private function eventRefusal(AttendanceSession $session, array $input, AccessContext $access, CarbonImmutable $today): ?RejectionCode
    {
        $date = CarbonImmutable::instance($session->attendance_date);
        $section = $this->section($session->section_id) ?? throw new LogicException("The section of session [{$session->id}] is not readable.");

        return $this->refusal($section, $date, $session->kind, $access, $today)
            ?? (self::statusAllowed($session, MarkStatus::from($input['status']), $input['left_at_period']) ? null : RejectionCode::StatusNotAllowed)
            ?? ($this->rosters->isPlaced($input['enrolment_id'], $section->id, $date) ? null : RejectionCode::EnrolmentNotInSection);
    }

    /** Why the caller may not take $kind of $section on $date, or null (S25). */
    private function refusal(Section $section, CarbonImmutable $date, SessionKind $kind, AccessContext $access, CarbonImmutable $today): ?RejectionCode
    {
        return match (true) {
            $kind === SessionKind::Period && ! $this->settings->bool(AttendanceSetting::PERIOD_ATTENDANCE) => RejectionCode::PeriodAttendanceOff,
            ! $this->mayTake($section, $date, $kind, $access) => RejectionCode::NotYourSection,
            $date->toDateString() > $today->toDateString() => RejectionCode::FutureDate,
            // A school day of another academic year is not one of this section's (M7).
            ! $this->calendar->isSchoolDay($date) || ! ($section->academicYear ?? throw new LogicException("The year of section [{$section->id}] is not readable."))->contains($date) => RejectionCode::NotASchoolDay,
            default => null,
        };
    }

    /**
     * A morning roll call: the day's roll-call taker holding attendance.roll_call.take, or anyone holding
     * attendance.roll_call.any; a period: anyone holding attendance.period.take, any section (S25).
     */
    private function mayTake(Section $section, CarbonImmutable $date, SessionKind $kind, AccessContext $access): bool
    {
        if ($kind === SessionKind::Period) {
            return $access->can(AttendancePermission::PERIOD_TAKE);
        }

        if ($access->can(AttendancePermission::ROLL_CALL_ANY)) {
            return true;
        }

        $key = sprintf('%s|%s', $section->id, $date->toDateString());
        if (! array_key_exists($key, $this->takers)) {
            $this->takers[$key] = $this->rollCall->forSection($section, $date);
        }

        return $access->can(AttendancePermission::ROLL_CALL_TAKE) && $this->takers[$key] === $access->staffId;
    }

    /**
     * A morning mark is present, absent or on leave; a period mark present, absent or left early, left early naming
     * the session's own period and nothing else a period (S44).
     */
    private static function statusAllowed(AttendanceSession $session, MarkStatus $status, ?int $leftAtPeriod): bool
    {
        if ($status === MarkStatus::LeftEarly) {
            return $session->kind === SessionKind::Period && $leftAtPeriod === $session->period_no;
        }

        return $leftAtPeriod === null && ($session->kind === SessionKind::Morning || $status !== MarkStatus::Leave);
    }

    /** Whether $date's month is finalised, read once per month for this push (B7-m1). */
    private function isFinalised(CarbonImmutable $date): bool
    {
        return $this->finalisedMonths[$date->format('Y-m')] ??= $this->finalised->contains($date);
    }

    private function section(string $id): ?Section
    {
        if (! array_key_exists($id, $this->sections)) {
            $this->sections[$id] = Section::query()->find($id);
        }

        return $this->sections[$id];
    }

    /**
     * The answers with each mark as the batch left it (null: refused, or no mark stored, a period's student counted
     * present).
     *
     * @param  list<array{id: string, outcome: string, code: string|null, applied: bool, mark: array{string, string}|null}>  $answers
     * @return list<array{id: string, outcome: string, code: string|null, mark: array{status: string, left_at_period: int|null}|null}>
     */
    private function withMarks(array $answers): array
    {
        $pairs = [];
        foreach ($answers as $answer) {
            if ($answer['mark'] !== null) {
                $pairs[] = $answer['mark'];
            }
        }
        $marks = $pairs === [] ? [] : AttendanceMark::query()
            ->whereIn('session_id', array_column($pairs, 0))
            ->whereIn('enrolment_id', array_column($pairs, 1))
            ->get()
            ->keyBy(fn (AttendanceMark $mark): string => $mark->session_id.'|'.$mark->enrolment_id)
            ->all();

        $out = [];
        foreach ($answers as $answer) {
            $mark = $answer['mark'] === null ? null : ($marks[$answer['mark'][0].'|'.$answer['mark'][1]] ?? null);
            $out[] = [
                'id' => $answer['id'],
                'outcome' => $answer['outcome'],
                'code' => $answer['code'],
                'mark' => $mark === null ? null : ['status' => $mark->status->value, 'left_at_period' => $mark->left_at_period],
            ];
        }

        return $out;
    }

    private static function date(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC') ?: throw new LogicException("Not a date: [{$date}].");
    }
}

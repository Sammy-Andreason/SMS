<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Queries\MonthlySummaries;
use App\Modules\Attendance\SessionKind;
use App\Platform\Database\Transactions;
use App\Platform\Sync\SyncCounter;
use LogicException;

/**
 * The one write path of attendance marks (S52): a mark is made or changed only here, so its change number, its
 * session's head count and its student's monthly summary (S200) always move together, in the caller's transaction.
 * A sync push and an accepted held event take the same path. Every caller holds the attendance stream's counter locked (SyncCounter::lock) before it
 * reads a mark, so two writers of one school's marks queue rather than race, a mark not made yet included.
 *
 * Inside batch() the head counts and summaries are recounted once, when the batch's work is done, rather than after
 * every mark: a push of thirty marks writes one session update (and one audit row) per session it touched, not
 * thirty (B2-m3). Nothing reads them in between.
 */
final class ApplyMark
{
    /** The sync counter stream of attendance changes (ARCH 6.3), shared with the pull. */
    public const string STREAM = 'attendance';

    /** @var array<string, array<string, int>>|null the open batch's sessions still to recount, id => their students' enrolment ids (as keys); null outside one */
    private ?array $pending = null;

    public function __construct(private readonly SyncCounter $counter, private readonly MonthlySummaries $summaries) {}

    /**
     * Runs $work, in which defaults() and handle() change marks, then recounts every session and summary it touched,
     * once each. A batch inside a batch joins the outer one.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function batch(callable $work): mixed
    {
        Transactions::requireTransaction('ApplyMark::batch()');

        if ($this->pending !== null) {
            return $work();
        }

        $this->pending = [];
        try {
            $result = $work();
            $this->settle($this->pending);

            return $result;
        } finally {
            $this->pending = null;
        }
    }

    /**
     * Saves a new morning session's default marks (S20), built unsaved by the caller: no event, so any event beats
     * them. Each takes its own change number; their students' summaries of the session's month are then recounted.
     *
     * @param  list<AttendanceMark>  $marks
     */
    public function defaults(AttendanceSession $session, array $marks): void
    {
        Transactions::requireTransaction('ApplyMark::defaults()');

        foreach ($marks as $mark) {
            if ($mark->exists || $mark->session_id !== $session->id || $mark->winning_event_id !== null) {
                throw new LogicException('ApplyMark::defaults() takes only new marks of the session, with no event.');
            }

            $mark->change_seq = $this->counter->next(self::STREAM);
            $mark->save();
        }

        $this->touched($session->id, array_map(fn (AttendanceMark $mark): string => $mark->enrolment_id, $marks));
    }

    /** The stored mark of $enrolmentId in $sessionId, or a new one for handle() to make. */
    public static function markFor(string $sessionId, string $enrolmentId): AttendanceMark
    {
        return AttendanceMark::query()->where('session_id', $sessionId)->where('enrolment_id', $enrolmentId)->first()
            ?? new AttendanceMark(['session_id' => $sessionId, 'enrolment_id' => $enrolmentId]);
    }

    /**
     * Makes $event the winner of $mark (a stored mark, or a new one of the event's session and student): its status,
     * period left at, winning event and a new change number; then the session's head count and the student's summary
     * of the session's month (a period mark too: a left-early day is counted there).
     */
    public function handle(AttendanceMark $mark, AttendanceMarkEvent $event): void
    {
        Transactions::requireTransaction('ApplyMark::handle()');

        if ($mark->session_id !== $event->session_id || $mark->enrolment_id !== $event->enrolment_id) {
            throw new LogicException('ApplyMark::handle() takes an event of the mark\'s own session and student.');
        }

        // The mark as the caller weighed the event against it must be the mark as stored, under its lock.
        if ($mark->exists) {
            $stored = AttendanceMark::query()->lockForUpdate()->findOrFail($mark->id);
            if ($stored->winning_event_id !== $mark->winning_event_id || $stored->change_seq !== $mark->change_seq) {
                throw new LogicException('ApplyMark::handle() was given a mark that has changed since it was read.');
            }
        }

        $mark->status = $event->status;
        $mark->left_at_period = $event->left_at_period;
        $mark->winning_event_id = $event->id;
        $mark->change_seq = $this->counter->next(self::STREAM);
        $mark->save();

        $this->touched($event->session_id, [$mark->enrolment_id]);
    }

    /**
     * Recounts $sessionId and its students' summaries now, or at the end of the open batch.
     *
     * @param  list<string>  $enrolmentIds
     */
    private function touched(string $sessionId, array $enrolmentIds): void
    {
        $touched = array_flip($enrolmentIds);
        if ($this->pending === null) {
            $this->settle([$sessionId => $touched]);

            return;
        }

        $this->pending[$sessionId] = ($this->pending[$sessionId] ?? []) + $touched;
    }

    /**
     * Each session's head count, then its students' summaries of the session's month, in one refresh.
     *
     * @param  array<string, array<string, int>>  $sessions  id => enrolment ids (as keys)
     */
    private function settle(array $sessions): void
    {
        $keys = [];
        foreach ($sessions as $id => $enrolmentIds) {
            $month = $this->recount($id)->attendance_date->format('Y-m');
            foreach (array_keys($enrolmentIds) as $enrolmentId) {
                $keys[] = ['enrolment_id' => $enrolmentId, 'month' => $month];
            }
        }
        $this->summaries->refresh($keys);
    }

    /**
     * The session's head count: its roster less the marks that are not present (absent, on leave, left early; a
     * period session holds only its exceptions), never below none. A morning session holds a mark for everyone, so
     * its roster is its marks: a student placed in the section by a back-dated placement after it was made joins it
     * with their first mark (B2-m10).
     */
    private function recount(string $sessionId): AttendanceSession
    {
        $session = AttendanceSession::query()->lockForUpdate()->findOrFail($sessionId);
        $marks = AttendanceMark::query()->where('session_id', $session->id);
        if ($session->kind === SessionKind::Morning) {
            $session->roster_count = (clone $marks)->count();
        }
        $away = $marks->where('status', '!=', MarkStatus::Present)->count();
        $session->present_count = max(0, $session->roster_count - $away);
        $session->save();

        return $session;
    }
}

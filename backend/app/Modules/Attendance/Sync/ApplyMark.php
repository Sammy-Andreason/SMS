<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Queries\MonthlySummaries;
use App\Platform\Database\Transactions;
use App\Platform\Sync\SyncCounter;
use LogicException;

/**
 * The one write path of attendance marks (S52): a mark is made or changed only here, so its change number, its
 * session's head count and its student's monthly summary (S200) always move together, in the caller's transaction.
 * A sync push and an accepted held event take the same path. Every caller holds the attendance stream's counter locked (SyncCounter::lock) before it
 * reads a mark, so two writers of one school's marks queue rather than race, a mark not made yet included.
 */
final readonly class ApplyMark
{
    /** The sync counter stream of attendance changes (ARCH 6.3), shared with the pull. */
    public const string STREAM = 'attendance';

    public function __construct(private SyncCounter $counter, private MonthlySummaries $summaries) {}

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

        $month = $session->attendance_date->format('Y-m');
        $this->summaries->refresh(array_map(fn (AttendanceMark $mark): array => ['enrolment_id' => $mark->enrolment_id, 'month' => $month], $marks));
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

        $session = $this->recount($event->session_id);
        $this->summaries->refresh([['enrolment_id' => $mark->enrolment_id, 'month' => $session->attendance_date->format('Y-m')]]);
    }

    /**
     * The session's head count: its roster less the marks that are not present (absent, on leave, left early; a
     * period session holds only its exceptions, a morning one a mark for everyone), never below none.
     */
    private function recount(string $sessionId): AttendanceSession
    {
        $session = AttendanceSession::query()->lockForUpdate()->findOrFail($sessionId);
        $away = AttendanceMark::query()->where('session_id', $session->id)->where('status', '!=', MarkStatus::Present)->count();
        $session->present_count = max(0, $session->roster_count - $away);
        $session->save();

        return $session;
    }
}

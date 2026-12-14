<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Listeners;

use App\Modules\Attendance\AttendanceSetting;
use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\Jobs\SendAbsenceAlert;
use App\Modules\Attendance\Jobs\SendPresentAfterAll;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AbsenceAlert;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\SessionKind;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;

/**
 * After a sync push commits (AttendanceBatchApplied), tells families of today's roll call (S29). For each student
 * whose morning mark an applied event set, on a session dated the school's today: absent, when recorded within
 * `attendance.alert_within_hours`, queues SendAbsenceAlert five minutes on (a slip corrected at once is never sent);
 * a day whose alert was already corrected is exempt from the window, so the family's last message never says present
 * while the mark says absent (S272); anything else queues SendPresentAfterAll whatever its recorded time, so a correction that syncs late still reaches a
 * family already alerted (I1). Only the student's last such event in the batch counts: it is the mark the batch left. Held, superseded and rejected events never arrive here, nor a held event the office accepts.
 * Yesterday's roll call synced this morning alerts nobody (Review Focus 1). The jobs re-read the mark.
 */
final readonly class AlertAbsences
{
    /** How long an absence waits before the family hears, in seconds. */
    public const int DELAY_SECONDS = 300;

    public function __construct(private SchoolClock $clock, private Settings $settings) {}

    public function handle(AttendanceBatchApplied $batch): void
    {
        $today = $this->clock->today()->toDateString();
        $since = $this->clock->now()->subHours($this->settings->int(AttendanceSetting::ALERT_WITHIN_HOURS));

        $events = AttendanceMarkEvent::query()
            ->whereIn('id', $batch->eventIds)
            ->where('outcome', EventOutcome::Applied)
            ->with('session')
            ->get()
            ->keyBy('id');

        /** @var array<string, AttendanceMarkEvent> $last enrolment id => its last event in the batch */
        $last = [];
        foreach ($batch->eventIds as $id) {
            $event = $events->get($id);
            if ($event === null
                || $event->session->kind !== SessionKind::Morning
                || $event->session->attendance_date->toDateString() !== $today) {
                continue;
            }
            $last[$event->enrolment_id] = $event;
        }

        foreach ($last as $enrolmentId => $event) {
            if ($event->status !== MarkStatus::Absent) {
                // A correction is told whenever it arrives: the job sends only when an alert went out (I1).
                SendPresentAfterAll::dispatch($enrolmentId, $today);
            } elseif ($event->effective_recorded_at->gte($since) || $this->toldPresentToday($enrolmentId, $today)) {
                SendAbsenceAlert::dispatch($enrolmentId, $today)->delay(self::DELAY_SECONDS);
            }
        }
    }

    /** Whether the family was already sent a "present after all" note for this day (a corrected alert exists). */
    private function toldPresentToday(string $enrolmentId, string $date): bool
    {
        return AbsenceAlert::query()
            ->where('enrolment_id', $enrolmentId)
            ->where('attendance_date', $date)
            ->whereNotNull('corrected_at')
            ->exists();
    }
}

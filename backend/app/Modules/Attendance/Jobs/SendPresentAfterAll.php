<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Jobs;

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AbsenceAlert;
use App\Modules\Attendance\Support\DayNotices;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use Illuminate\Support\Facades\DB;

/**
 * Tells the family a student is "marked present after all" (S29), or that the absence was changed to leave (S188),
 * queued by AlertAbsences when today's morning mark moves off absent. Only when an open absence alert (not yet
 * corrected) covers the day and the mark is still not absent: corrected_at is set (once, the row's frozen rule) and
 * the family told, in one transaction. So one note per alert, and none for a student whose absence was never sent.
 */
final class SendPresentAfterAll extends SchoolJob
{
    public int $tries = 3;

    public function __construct(public readonly string $enrolmentId, public readonly string $date)
    {
        parent::__construct();
        $this->onQueue(Queues::NOTIFICATIONS);
    }

    public function handle(DayNotices $notices): void
    {
        DB::transaction(function () use ($notices): void {
            $mark = $notices->lockedMorningMark($this->enrolmentId, $this->date);
            if ($mark === null || $mark->status === MarkStatus::Absent) {
                return;
            }

            $alert = AbsenceAlert::query()
                ->where('enrolment_id', $this->enrolmentId)
                ->where('attendance_date', $this->date)
                ->whereNull('corrected_at')
                ->lockForUpdate()
                ->first();
            if ($alert === null) {
                return;
            }

            $alert->corrected_at = now();
            $alert->save();
            $notices->tell('attendance.present_after_all', $mark);
        });
    }
}

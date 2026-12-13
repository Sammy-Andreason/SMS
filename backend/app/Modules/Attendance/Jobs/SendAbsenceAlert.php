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
 * Tells the family a student is absent from today's roll call (S29), queued by AlertAbsences five minutes after the
 * mark. It re-reads the morning mark and sends only if it is still absent and no open alert (one not yet corrected)
 * covers the day: so an absence saved again, a replayed push or a retry never sends twice, while an absence marked
 * again after the family was told "present after all" is a new spell and alerted again (S188). The table allows one
 * open alert per enrolment and day, and every attendance writer queues behind the counter lock taken first. The row
 * and the notices are one transaction: a failed send leaves no row, and the retry sends.
 */
final class SendAbsenceAlert extends SchoolJob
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
            if ($mark === null || $mark->status !== MarkStatus::Absent) {
                return;
            }

            // An open alert (not yet corrected) already told the family of this absent spell.
            $open = AbsenceAlert::query()->where('enrolment_id', $this->enrolmentId)->where('attendance_date', $this->date)->whereNull('corrected_at')->exists();
            if ($open) {
                return;
            }

            AbsenceAlert::query()->create(['enrolment_id' => $this->enrolmentId, 'attendance_date' => $this->date, 'sent_at' => now()]);
            $notices->tell('attendance.absent', $mark);
        });
    }
}

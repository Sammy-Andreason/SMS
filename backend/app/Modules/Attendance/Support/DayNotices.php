<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Support;

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\SessionKind;
use App\Modules\Attendance\Sync\ApplyMark;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\Section;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\AppNotice;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Notifier;
use App\Platform\Sync\SyncCounter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * What SendAbsenceAlert and SendPresentAfterAll share: the day's morning mark, read behind the attendance counter's
 * lock (the lock every push takes first, S152, so no push changes the mark while the family is told), and the notice
 * to each of the student's family (Audiences::familyOf), in the prototype's words: a guardian reads the child's name,
 * the student reads "you". The push carries none of it (S9).
 */
final readonly class DayNotices
{
    /** The notice types, by the key of their text under `attendance.notice.`. */
    public const array TEXT_KEYS = ['attendance.absent' => 'absent', 'attendance.present_after_all' => 'present_after_all'];

    public function __construct(private SyncCounter $counter, private Audiences $audiences, private Notifier $notifier) {}

    /**
     * Takes the attendance counter's lock, then reads $enrolmentId's morning mark of $date, or null when no roll call
     * holds one. Call inside a transaction.
     */
    public function lockedMorningMark(string $enrolmentId, string $date): ?AttendanceMark
    {
        $this->counter->lock(ApplyMark::STREAM);

        return AttendanceMark::query()
            ->where('enrolment_id', $enrolmentId)
            ->whereHas('session', fn (Builder $session): Builder => $session->where('kind', SessionKind::Morning)->where('attendance_date', $date))
            ->with('session')
            // A student moved between sections that day could hold two: the one changed last stands.
            ->orderByDesc('change_seq')
            ->first();
    }

    /** Tells each of the student's family $type about $mark's morning roll call. */
    public function tell(string $type, AttendanceMark $mark): void
    {
        $key = 'attendance.notice.'.(self::TEXT_KEYS[$type] ?? throw new LogicException("Not a day notice: [{$type}]."));
        // An absence changed to leave is not "present after all" (S188).
        if ($type === 'attendance.present_after_all' && $mark->status === MarkStatus::Leave) {
            $key .= '.leave';
        }
        $session = $mark->session;
        $student = Enrolment::query()->with('student')->findOrFail($mark->enrolment_id)->student
            ?? throw new LogicException("The student of enrolment [{$mark->enrolment_id}] is not readable.");
        $section = Section::query()->with('schoolClass')->findOrFail($session->section_id);
        $place = [
            'section' => $section->label(),
            'date' => CarbonImmutable::instance($session->attendance_date)->format('D j M'),
        ];
        $subject = __('attendance.notice.'.self::TEXT_KEYS[$type].'.subject');

        foreach ($this->audiences->familyOf($student->id) as $to) {
            [$title, $body] = $to->kind === SubjectKind::Student->value
                ? [__($key.'.self.title'), __($key.'.self.body', $place)]
                : [__($key.'.title', ['name' => $student->first_name]), __($key.'.body', ['name' => $student->fullName(), ...$place])];

            $this->notifier->notify($type, $to, new AppNotice($title, $body, 'attendance.day', $session->id, $student->id, $subject));
        }
    }
}

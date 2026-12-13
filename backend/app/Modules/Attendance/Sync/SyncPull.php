<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Http\Api\V1\Resources\SyncPullResult;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Queries\ChildLeaveDays;
use App\Modules\Attendance\Queries\RollCallTaker;
use App\Modules\Attendance\Queries\Rosters;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * A sync pull (ARCH 6.3): what the app downloads.
 *
 * - The sections: those whose morning roll call the caller takes today (`takes_roll_call`); with period attendance
 *   on and attendance.period.take held, every other current section too, for its periods (S27).
 * - Each section's roster today (Rosters, Review Focus 3), a student on an accepted child leave today pre-filled
 *   `leave` (ChildLeaveDays: the roster is today's placements, so the school's leave list for today is enough).
 * - Every session of those sections from the review window's first day to today.
 * - Their marks changed after the cursor.
 *
 * The cursor is the greatest change number the pull returned, or the one given when none. Change numbers become
 * visible in commit order (SyncCounter), so no mark at or below it is still to commit. The pull takes no lock and
 * never waits for a push.
 *
 * A cursor holds for the sections and window it was earned in (S163). Marks at or below it are not sent again:
 * - for a section new to the caller's list;
 * - for a day the window has grown back to.
 * In either case the app pulls again from 0.
 *
 * The push answer's `cursor` is not a pull cursor (S155, S162).
 */
final readonly class SyncPull
{
    private const string PERIOD_ATTENDANCE = 'attendance.period_attendance';

    private const string REVIEW_WINDOW = 'attendance.review_window_school_days';

    /** How far back the window's first day is looked for (a calendar with no school days in a year ends it there). */
    private const int LOOK_BACK_DAYS = 366;

    public function __construct(
        private RollCallTaker $rollCall,
        private Rosters $rosters,
        private SchoolCalendar $calendar,
        private Settings $settings,
        private SchoolClock $clock,
        private ChildLeaveDays $leave,
    ) {}

    public function handle(int $cursor): SyncPullResult
    {
        $access = AccessContext::require(AttendancePermission::SYNC);
        // As the push (S156): a caller with no staff record takes nothing.
        $staffId = $access->staffId ?? throw new AuthorizationException;
        $today = $this->clock->today();
        $from = $this->windowFrom($today);
        $periodAttendance = $this->settings->bool(self::PERIOD_ATTENDANCE);

        // The day's roll-call taker, when the push would let them take it (S156, S164).
        $mayTakeRollCall = $access->can(AttendancePermission::ROLL_CALL_TAKE) || $access->can(AttendancePermission::ROLL_CALL_ANY);
        $rollCalls = $mayTakeRollCall ? $this->rollCall->sectionsFor($staffId, $today)->all() : [];
        $takes = array_fill_keys(array_map(fn (Section $section): string => $section->id, $rollCalls), true);
        $sections = new Collection($periodAttendance && $access->can(AttendancePermission::PERIOD_TAKE)
            ? Section::query()
                ->where('status', SectionStatus::Active)
                ->whereHas('academicYear', fn (Builder $year): Builder => $year->where('status', AcademicYearStatus::Current))
                ->inClassOrder()
                ->get()
                ->all()
            : $rollCalls);
        $sections->loadMissing('schoolClass');
        $sectionIds = $sections->modelKeys();

        $inWindow = fn (Builder $session): Builder => $session
            ->whereIn('section_id', $sectionIds)
            ->where('attendance_date', '>=', $from->toDateString())
            ->where('attendance_date', '<=', $today->toDateString());

        // Marks first, in one statement, then sessions: a session is committed before (or with) its marks and is never
        // deleted, so every mark returned has its session in the answer.
        $marks = AttendanceMark::query()
            ->where('change_seq', '>', $cursor)
            ->whereHas('session', $inWindow)
            ->orderBy('change_seq')
            ->get();
        $sessions = $inWindow(AttendanceSession::query())
            ->orderBy('attendance_date')->orderBy('section_id')->orderBy('kind')->orderBy('period_no')->orderBy('id')
            ->get();

        $onLeave = array_flip($this->leave->anyOn($today));
        $pulled = [];
        foreach ($sections as $section) {
            $roster = $this->rosters->forSection($section, $today);
            $prefills = [];
            foreach ($roster as $enrolment) {
                if (isset($onLeave[$enrolment->student_id])) {
                    $prefills[$enrolment->id] = 'leave';
                }
            }
            $pulled[] = new PulledSection($section, isset($takes[$section->id]), $roster, $prefills);
        }

        $last = $marks->last();

        return new SyncPullResult([
            'cursor' => (string) ($last instanceof AttendanceMark ? $last->change_seq : $cursor),
            'today' => $today->toDateString(),
            'period_attendance' => $periodAttendance,
            'review_window_from' => $from->toDateString(),
            'sections' => $pulled,
            'sessions' => $sessions,
            'marks' => $marks,
        ]);
    }

    /**
     * The window's first day: the earliest day whose session a push changes without review. That is the earliest day
     * with at most the review window's school days after it up to today, ConflictRule::mustHold's line (S161).
     */
    private function windowFrom(CarbonImmutable $today): CarbonImmutable
    {
        $window = $this->settings->int(self::REVIEW_WINDOW);
        $from = $today;
        // The school days after $from, up to today (SchoolCalendar::schoolDaysAgo).
        $after = 0;

        for ($back = 0; $back < self::LOOK_BACK_DAYS; $back++) {
            $after += $this->calendar->isSchoolDay($from) ? 1 : 0;
            if ($after > $window) {
                break;
            }
            $from = $from->subDay();
        }

        return $from;
    }
}

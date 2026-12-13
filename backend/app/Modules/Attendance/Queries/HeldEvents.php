<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\SessionKind;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\Section;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The held mark events not yet decided (ARCH 6.2; the review screen and the finalise screen, B7), of the current school
 * (the models' school scope): outcome held_for_review and no review decision, which the partial index on
 * (school_id, received_at) covers.
 */
final readonly class HeldEvents
{
    /**
     * The oldest $limit undecided held events, by received time then id, each with what the review screen shows: the
     * student, the section, the day (and period), the status it asks for and the mark it would change (present when
     * the student has no mark, as a period's student without an exception), who recorded it, and when it was recorded
     * (the server's corrected time) and received.
     *
     * @return list<array{id: string, student: string, section: string, date: Carbon, period: int|null, to: MarkStatus, from: MarkStatus, recordedBy: string, recordedAt: Carbon, receivedAt: Carbon}>
     */
    public function oldest(int $limit): array
    {
        $events = self::waiting()->with('session')->orderBy('received_at')->orderBy('id')->limit($limit)->get();
        if ($events->isEmpty()) {
            return [];
        }

        $enrolments = Enrolment::query()->with('student')->whereKey($events->pluck('enrolment_id')->unique()->values()->all())->get()->keyBy('id');
        $sections = Section::query()->with('schoolClass')->whereKey($events->map(fn (AttendanceMarkEvent $event): string => $event->session->section_id)->unique()->values()->all())->get()->keyBy('id');
        $staff = Staff::query()->whereKey($events->pluck('recorded_by_staff_id')->unique()->values()->all())->get(['id', 'name'])
            ->mapWithKeys(fn (Staff $member): array => [$member->id => $member->name]);
        $marks = AttendanceMark::query()->whereIn('session_id', $events->pluck('session_id')->unique()->values()->all())->get()
            ->mapWithKeys(fn (AttendanceMark $mark): array => [$mark->session_id.'|'.$mark->enrolment_id => $mark->status]);

        return array_values($events->map(function (AttendanceMarkEvent $event) use ($enrolments, $sections, $staff, $marks): array {
            $student = $enrolments->get($event->enrolment_id)?->student;
            $from = $marks->get($event->session_id.'|'.$event->enrolment_id);

            return [
                'id' => $event->id,
                'student' => $student === null ? '' : $student->fullName(),
                'section' => $sections->get($event->session->section_id)?->label() ?? '',
                'date' => $event->session->attendance_date,
                'period' => $event->session->kind === SessionKind::Period ? $event->session->period_no : null,
                'to' => $event->status,
                'from' => $from instanceof MarkStatus ? $from : MarkStatus::Present,
                'recordedBy' => $staff->get($event->recorded_by_staff_id) ?? '',
                'recordedAt' => $event->effective_recorded_at,
                'receivedAt' => $event->received_at,
            ];
        })->all());
    }

    /** How many undecided held events there are. */
    public function count(): int
    {
        return self::waiting()->count();
    }

    /**
     * How many undecided held events there are for each month (Y-m) of their session's day.
     *
     * @return array<string, int>
     */
    public function countByMonth(): array
    {
        $rows = self::waiting()
            ->join('attendance_sessions', 'attendance_sessions.id', '=', 'attendance_mark_events.session_id')
            ->selectRaw("to_char(attendance_sessions.attendance_date, 'YYYY-MM') as month, count(*) as waiting")
            ->groupByRaw('1')
            ->toBase()
            ->get();

        $out = [];
        foreach ($rows as $row) {
            if (is_string($row->month) && is_numeric($row->waiting)) {
                $out[$row->month] = (int) $row->waiting;
            }
        }

        return $out;
    }

    /** @return Builder<AttendanceMarkEvent> */
    private static function waiting(): Builder
    {
        return AttendanceMarkEvent::query()
            ->where('attendance_mark_events.outcome', EventOutcome::HeldForReview)
            ->whereNull('attendance_mark_events.review_decision');
    }
}

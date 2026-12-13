<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\Contracts\RollCallStatus;
use App\Modules\Attendance\Contracts\SectionRollCall;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\SessionKind;
use App\Modules\People\EnrolmentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * RollCallStatus for the current school (S47): the current year's not void sections and their morning sessions of a
 * day. A day that is not a school day (a closure entered after a roll call included, S208) has nothing missing and
 * no counts; forDay() still lists every section, with what was taken.
 */
final readonly class RollCallDay implements RollCallStatus
{
    public function __construct(private SchoolCalendar $calendar, private RollCallTaker $takers) {}

    public function missingOn(CarbonImmutable $date): array
    {
        if (! $this->calendar->isSchoolDay($date)) {
            return [];
        }

        $sessions = $this->sessions($date);

        return array_values(array_filter(
            array_map(fn (Section $section): string => $section->id, $this->sections()->all()),
            fn (string $id): bool => ! isset($sessions[$id]),
        ));
    }

    public function forDay(CarbonImmutable $date): array
    {
        $sessions = $this->sessions($date);
        $out = [];

        foreach ($this->sections() as $section) {
            $session = $sessions[$section->id] ?? null;
            $out[] = new SectionRollCall(
                $section->id,
                $this->takers->forSection($section, $date),
                $session !== null,
                // Every session is stored with its completed time (the push's arrival), never null.
                $session === null ? null : CarbonImmutable::instance($session->completed_at),
                $session?->taken_by_staff_id,
            );
        }

        return $out;
    }

    public function studentCounts(CarbonImmutable $date): array
    {
        $counts = ['present' => 0, 'absent' => 0, 'leave' => 0];
        if (! $this->calendar->isSchoolDay($date)) {
            return $counts;
        }

        $rows = DB::table('attendance_marks as m')
            ->join('attendance_sessions as s', 's.id', '=', 'm.session_id')
            ->join('enrolments as e', 'e.id', '=', 'm.enrolment_id')
            ->where('s.kind', SessionKind::Morning->value)
            ->where('s.attendance_date', $date->toDateString())
            ->whereIn('s.section_id', array_map(fn (Section $section): string => $section->id, $this->sections()->all()))
            ->where('e.status', '!=', EnrolmentStatus::Void->value)
            ->whereExists(fn (QueryBuilder $placement): QueryBuilder => $placement->selectRaw('1')->from('enrolment_placements as p')
                ->whereColumn('p.enrolment_id', 'm.enrolment_id')->whereColumn('p.section_id', 's.section_id')
                ->whereColumn('p.starts_on', '<=', 's.attendance_date')
                ->where(fn (QueryBuilder $open): QueryBuilder => $open->whereNull('p.ends_on')->orWhereColumn('p.ends_on', '>=', 's.attendance_date')))
            ->groupBy('m.status')
            ->selectRaw('m.status, count(*) as n')
            ->get();

        foreach ($rows as $row) {
            $status = MarkStatus::tryFrom(is_string($row->status) ? $row->status : '');
            if ($status !== null && array_key_exists($status->value, $counts)) {
                $counts[$status->value] = is_numeric($row->n) ? (int) $row->n : 0;
            }
        }

        return $counts;
    }

    /** @return Collection<int, Section> */
    private function sections(): Collection
    {
        return Section::query()
            ->where('status', SectionStatus::Active)
            ->whereHas('academicYear', fn (Builder $year): Builder => $year->where('status', AcademicYearStatus::Current))
            ->inClassOrder()
            ->get();
    }

    /** @return array<string, AttendanceSession> section id => its morning session on $date */
    private function sessions(CarbonImmutable $date): array
    {
        $sessions = [];
        foreach (AttendanceSession::query()->where('kind', SessionKind::Morning)->where('attendance_date', $date->toDateString())->get() as $session) {
            $sessions[$session->section_id] = $session;
        }

        return $sessions;
    }
}

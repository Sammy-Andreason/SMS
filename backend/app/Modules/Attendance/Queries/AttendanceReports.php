<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\SessionKind;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\Section;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The attendance reports (spec "Reports"; Review Focus 3 and 5). A student's day counts only when it is a school day
 * by the calendar as it stands now (a closure entered after the roll call takes the day out, the marks kept, S32)
 * and the student was placed in the section that day; then by its morning mark (present, absent or on leave; a
 * present day with a left-early period mark is also left early, S44, S201), or as a day with no roll call when the
 * section had no morning session. A period never runs past today (S202). A month or a year is read from the
 * monthly summaries less the marks they hold that the report does not count; a day or a range from the marks; both
 * agree (S200).
 *
 * @phpstan-type Counts array{school_days: int, present: int, absent: int, leave: int, left_early: int, no_roll_call: int, percent_present: float}
 */
final readonly class AttendanceReports
{
    public function __construct(
        private SchoolCalendar $calendar,
        private SchoolClock $clock,
        private MorningMarks $marks,
        private MonthlySummaries $summaries,
    ) {}

    /**
     * $enrolment's days over $period, in any section it was placed in; all zeros for no enrolment (S205).
     *
     * @return Counts
     */
    public function student(?Enrolment $enrolment, ReportPeriod $period): array
    {
        if ($enrolment === null) {
            return self::counted(['present' => 0, 'absent' => 0, 'leave' => 0, 'left_early' => 0], 0, 0);
        }

        return $this->tally([$enrolment->id], $period, null)[$enrolment->id];
    }

    /**
     * $section's students over $period (every not void enrolment placed in it on a day of the period, by roll number
     * then name), each counted only on the days placed in it, and the class percentage: the present days out of the
     * school days each student was placed (S45), to one decimal.
     *
     * @return array{rows: list<array{enrolment_id: string, student_id: string, name: string, school_days: int, present: int, absent: int, leave: int, left_early: int, no_roll_call: int, percent_present: float}>, percent_present: float}
     */
    public function section(Section $section, ReportPeriod $period): array
    {
        $name = fn (string $column): Builder => Student::query()->select($column)->whereColumn('students.id', 'enrolments.student_id');
        $enrolments = Enrolment::query()
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('placements', fn (Builder $placement): Builder => self::overlapping($placement->where('section_id', $section->id), $period))
            ->with('student')
            ->orderByRaw('roll_no asc nulls last')->orderBy($name('first_name'))->orderBy($name('last_name'))->orderBy('id')
            ->get();

        $counts = $this->tally(array_values($enrolments->modelKeys()), $period, $section->id);
        $rows = [];
        [$present, $days] = [0, 0];

        foreach ($enrolments as $enrolment) {
            $count = $counts[$enrolment->id];
            $rows[] = ['enrolment_id' => $enrolment->id, 'student_id' => $enrolment->student_id, 'name' => $enrolment->student->fullName(), ...$count];
            $present += $count['present'];
            $days += $count['school_days'];
        }

        return ['rows' => $rows, 'percent_present' => self::percent($present, $days)];
    }

    /**
     * The students marked absent or on leave at the morning roll call of $date, of the sections given (null: all),
     * by section in the classes' order, then roll number and name. None when $date is not a school day.
     *
     * @param  list<string>|null  $sectionIds
     * @return list<array{student_id: string, name: string, section: string, status: string}>
     */
    public function absentOn(CarbonImmutable $date, ?array $sectionIds): array
    {
        if (! $this->calendar->isSchoolDay($date) || $sectionIds === []) {
            return [];
        }

        $rows = DB::table('attendance_marks as m')
            ->join('attendance_sessions as s', 's.id', '=', 'm.session_id')
            ->join('enrolments as e', 'e.id', '=', 'm.enrolment_id')
            ->join('students as st', 'st.id', '=', 'e.student_id')
            ->where('s.kind', SessionKind::Morning->value)
            ->where('s.attendance_date', $date->toDateString())
            ->whereIn('m.status', [MarkStatus::Absent->value, MarkStatus::Leave->value])
            ->where('e.status', '!=', EnrolmentStatus::Void->value)
            ->when($sectionIds !== null, fn (QueryBuilder $marks): QueryBuilder => $marks->whereIn('s.section_id', $sectionIds ?? []))
            ->whereExists(fn (QueryBuilder $placement): QueryBuilder => $placement->selectRaw('1')->from('enrolment_placements as p')
                ->whereColumn('p.enrolment_id', 'm.enrolment_id')->whereColumn('p.section_id', 's.section_id')
                ->whereColumn('p.starts_on', '<=', 's.attendance_date')
                ->where(fn (QueryBuilder $open): QueryBuilder => $open->whereNull('p.ends_on')->orWhereColumn('p.ends_on', '>=', 's.attendance_date')))
            ->orderByRaw('e.roll_no asc nulls last')->orderBy('st.first_name')->orderBy('st.last_name')->orderBy('e.id')
            ->get(['st.id as student_id', 'st.first_name', 'st.last_name', 's.section_id', 'm.status']);

        $sections = Section::query()->with('schoolClass')->whereKey($rows->pluck('section_id')->unique()->all())->inClassOrder()->get();
        $out = [];
        foreach ($sections as $section) {
            foreach ($rows->where('section_id', $section->id) as $row) {
                $out[] = [
                    'student_id' => self::text($row->student_id),
                    'name' => self::text($row->first_name).' '.self::text($row->last_name),
                    'section' => $section->label(),
                    'status' => self::text($row->status),
                ];
            }
        }

        return $out;
    }

    /**
     * Each enrolment's counts over $period, in $sectionId only when given.
     *
     * @param  list<string>  $enrolmentIds
     * @return array<string, Counts>
     */
    private function tally(array $enrolmentIds, ReportPeriod $period, ?string $sectionId): array
    {
        $from = $period->from;
        $today = ReportPeriod::day($this->clock->today());
        $to = $period->to->greaterThan($today) ? $today : $period->to;
        if ($to->lessThan($from)) {
            return array_fill_keys($enrolmentIds, self::counted(MorningMarks::NONE, 0, 0));
        }

        $schoolDays = array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $this->calendar->schoolDaysBetween($from, $to));
        [$placed, $missing] = $this->placedDays($enrolmentIds, $from, $to, $schoolDays, $sectionId);

        if ($period->readsSummaries()) {
            $sums = $this->summaries->sums($enrolmentIds, $from, $to);
            $split = $this->marks->split($enrolmentIds, $from->startOfMonth(), $to->endOfMonth()->startOfDay(), $from, $to, $schoolDays, $sectionId);
            $marks = [];
            foreach ($enrolmentIds as $id) {
                $sum = $sums[$id] ?? MorningMarks::NONE;
                $excluded = $split[$id]['excluded'] ?? MorningMarks::NONE;
                $marks[$id] = array_map(fn (string $key): int => $sum[$key] - $excluded[$key], ['present' => 'present', 'absent' => 'absent', 'leave' => 'leave', 'left_early' => 'left_early']);
            }
        } else {
            $split = $this->marks->split($enrolmentIds, $from, $to, $from, $to, $schoolDays, $sectionId);
            $marks = array_map(fn (array $one): array => $one['counted'], $split);
        }

        $out = [];
        foreach ($enrolmentIds as $id) {
            $out[$id] = self::counted($marks[$id] ?? MorningMarks::NONE, $placed[$id] ?? 0, $missing[$id] ?? 0);
        }

        return $out;
    }

    /**
     * Per enrolment: the school days placed (in $sectionId when given), and those whose section had no morning
     * session.
     *
     * @param  list<string>  $enrolmentIds
     * @param  list<string>  $schoolDays
     * @return array{array<string, int>, array<string, int>}
     */
    private function placedDays(array $enrolmentIds, CarbonImmutable $from, CarbonImmutable $to, array $schoolDays, ?string $sectionId): array
    {
        $placements = EnrolmentPlacement::query()
            ->whereIn('enrolment_id', $enrolmentIds)
            ->when($sectionId !== null, fn (Builder $placement): Builder => $placement->where('section_id', $sectionId))
            ->where('starts_on', '<=', $to->toDateString())
            ->where(fn (Builder $open): Builder => $open->whereNull('ends_on')->orWhere('ends_on', '>=', $from->toDateString()))
            ->get(['enrolment_id', 'section_id', 'starts_on', 'ends_on']);

        $taken = [];
        $sessions = AttendanceSession::query()
            ->where('kind', SessionKind::Morning)
            ->whereIn('section_id', $placements->pluck('section_id')->unique()->all())
            ->whereBetween('attendance_date', [$from->toDateString(), $to->toDateString()])
            ->get(['section_id', 'attendance_date']);
        foreach ($sessions as $session) {
            $taken[$session->section_id.'|'.$session->attendance_date->toDateString()] = true;
        }

        [$placed, $missing] = [[], []];
        foreach ($placements as $placement) {
            foreach ($schoolDays as $day) {
                if ($placement->covers($day)) {
                    $placed[$placement->enrolment_id] = ($placed[$placement->enrolment_id] ?? 0) + 1;
                    if (! isset($taken[$placement->section_id.'|'.$day])) {
                        $missing[$placement->enrolment_id] = ($missing[$placement->enrolment_id] ?? 0) + 1;
                    }
                }
            }
        }

        return [$placed, $missing];
    }

    /**
     * @param  Builder<EnrolmentPlacement>  $placement
     * @return Builder<EnrolmentPlacement>
     */
    private static function overlapping(Builder $placement, ReportPeriod $period): Builder
    {
        return $placement->where('starts_on', '<=', $period->to->toDateString())
            ->where(fn (Builder $open): Builder => $open->whereNull('ends_on')->orWhere('ends_on', '>=', $period->from->toDateString()));
    }

    /**
     * @param  array{present: int, absent: int, leave: int, left_early: int}  $marks
     * @return Counts
     */
    private static function counted(array $marks, int $schoolDays, int $noRollCall): array
    {
        return [
            'school_days' => $schoolDays,
            'present' => $marks['present'],
            'absent' => $marks['absent'],
            'leave' => $marks['leave'],
            'left_early' => $marks['left_early'],
            'no_roll_call' => $noRollCall,
            'percent_present' => self::percent($marks['present'], $schoolDays),
        ];
    }

    /** $part out of $whole as a percentage to one decimal; none of none is 0. */
    private static function percent(int $part, int $whole): float
    {
        return $whole === 0 ? 0.0 : round($part * 100 / $whole, 1);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}

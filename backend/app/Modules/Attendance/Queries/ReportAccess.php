<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\Attendance\AttendancePermission as P;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see which attendance report (B6). `view_all`: every section and student. `view_own`: the sections the
 * caller is class facilitator of, or takes today's roll call of, and every student ever placed in one of them
 * (S207). `view_child`: the caller's current children still at the school (M3). `view_self`: the caller's own
 * record. Anything else is answered as if it did not exist (404).
 */
final readonly class ReportAccess
{
    public function __construct(private RollCallTaker $takers, private SchoolClock $clock) {}

    /**
     * The sections the caller may see: null for every one.
     *
     * @return list<string>|null
     */
    public function sectionIds(AccessContext $access): ?array
    {
        if ($access->can(P::REPORTS_VIEW_ALL)) {
            return null;
        }

        if (! $access->can(P::REPORTS_VIEW_OWN) || $access->staffId === null) {
            return [];
        }

        $facilitated = Section::query()->where('class_facilitator_staff_id', $access->staffId)->pluck('id')->all();
        $taken = $this->takers->sectionsFor($access->staffId, $this->clock->today())->pluck('id')->all();

        return array_values(array_unique(array_filter([...$facilitated, ...$taken], is_string(...))));
    }

    public function maySeeSection(AccessContext $access, Section $section): bool
    {
        $ids = $this->sectionIds($access);

        return $ids === null || in_array($section->id, $ids, true);
    }

    public function maySeeStudent(AccessContext $access, Student $student): bool
    {
        if ($access->can(P::REPORTS_VIEW_SELF) && $access->studentId === $student->id) {
            return true;
        }

        if (in_array($student->id, $this->childIds($access), true)) {
            return true;
        }

        $sections = $this->sectionIds($access);

        return $sections === null || ($sections !== [] && Enrolment::query()
            ->where('student_id', $student->id)
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('placements', fn (Builder $placement): Builder => $placement->whereIn('section_id', $sections))
            ->exists());
    }

    /**
     * The not void enrolment of $student a report of $period reads: the one of the academic year holding the
     * period's first day (S205); null when there is none.
     */
    public function enrolmentFor(Student $student, ReportPeriod $period): ?Enrolment
    {
        $day = $period->from->toDateString();

        return Enrolment::query()
            ->where('student_id', $student->id)
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('academicYear', fn (Builder $year): Builder => $year->where('starts_on', '<=', $day)->where('ends_on', '>=', $day))
            ->orderBy('id')
            ->first();
    }

    /**
     * Today's absentees the caller may see (S206): those of their sections for staff, else their own children's, or
     * their own row for a student.
     *
     * @return list<array{student_id: string, name: string, section: string, status: string}>
     */
    public function absentToday(AccessContext $access, AttendanceReports $reports): array
    {
        $sections = $this->sectionIds($access);
        if ($sections === null || $sections !== []) {
            return $reports->absentOn($this->clock->today(), $sections);
        }

        $own = $this->childIds($access);
        if ($access->can(P::REPORTS_VIEW_SELF) && $access->studentId !== null) {
            $own[] = $access->studentId;
        }

        return $own === [] ? [] : array_values(array_filter(
            $reports->absentOn($this->clock->today(), null),
            fn (array $row): bool => in_array($row['student_id'], $own, true),
        ));
    }

    /** @return list<string> the students still at the school the caller is a current guardian of, when they may see a child's report */
    private function childIds(AccessContext $access): array
    {
        if (! $access->can(P::REPORTS_VIEW_CHILD) || $access->guardianIds === []) {
            return [];
        }

        return array_values(array_filter(
            GuardianStudent::query()->currentChild()->whereIn('guardian_id', $access->guardianIds)->pluck('student_id')->unique()->all(),
            is_string(...),
        ));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Queries;

use App\Modules\Discipline\DisciplinePermission;
use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\AccessContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who sees which discipline notes (spec "Who sees what"), in the current school. One person may be staff, a parent
 * and a student at once, so the rules are a union, each under its permission:
 *  - `discipline.note.view_all`: every note;
 *  - `discipline.note.create` with a staff record: the notes they wrote, and every note of a student whose current
 *    section they are the class facilitator of;
 *  - `discipline.note.view_child`: the notes of their current children (a current link to a student still at the
 *    school, S150; S214);
 *  - `discipline.note.view_self`: their own.
 * An access with none of these sees nothing.
 */
final class NoteVisibility
{
    /**
     * @return Builder<DisciplineNote>
     */
    public static function for(AccessContext $access): Builder
    {
        $query = DisciplineNote::query();

        if ($access->can(DisciplinePermission::NOTE_VIEW_ALL)) {
            return $query;
        }

        return $query->where(function (Builder $any) use ($access): void {
            // Nothing unless a rule below adds it (an empty group would match every note).
            $any->whereRaw('false');

            if ($access->staffId !== null && $access->can(DisciplinePermission::NOTE_CREATE)) {
                $any->orWhere('discipline_notes.author_staff_id', $access->staffId)
                    ->orWhereIn('discipline_notes.student_id', self::studentsOfClassFacilitator($access->staffId));
            }

            if ($access->guardianIds !== [] && $access->can(DisciplinePermission::NOTE_VIEW_CHILD)) {
                $any->orWhereIn('discipline_notes.student_id', self::currentChildren($access->guardianIds));
            }

            if ($access->studentId !== null && $access->can(DisciplinePermission::NOTE_VIEW_SELF)) {
                $any->orWhere('discipline_notes.student_id', $access->studentId);
            }
        });
    }

    /**
     * The parent rule alone: the notes of the caller's current children (none without `discipline.note.view_child`).
     *
     * @return Builder<DisciplineNote>
     */
    public static function forFamily(AccessContext $access): Builder
    {
        $children = $access->can(DisciplinePermission::NOTE_VIEW_CHILD) ? $access->guardianIds : [];

        return DisciplineNote::query()->whereIn('discipline_notes.student_id', self::currentChildren($children));
    }

    /**
     * Adds the student's name (`student_name`) and the author's (`author_name`) to each note, for NoteResource.
     *
     * @param  Builder<DisciplineNote>  $query
     * @return Builder<DisciplineNote>
     */
    public static function withNames(Builder $query): Builder
    {
        return $query->select('discipline_notes.*')
            ->selectSub(Student::query()->selectRaw("first_name || ' ' || last_name")->whereColumn('students.id', 'discipline_notes.student_id'), 'student_name')
            ->selectSub(Staff::query()->select('name')->whereColumn('staff.id', 'discipline_notes.author_staff_id'), 'author_name');
    }

    /** The class facilitator of the student's current section (this year's enrolment, its open placement), or null. */
    public static function classFacilitatorOf(string $studentId): ?string
    {
        $student = Student::query()->with('currentEnrolment.currentPlacement.section')->find($studentId);
        $enrolment = $student?->currentEnrolment;

        return $enrolment?->status === EnrolmentStatus::Active ? $enrolment->currentPlacement?->section?->class_facilitator_staff_id : null;
    }

    /**
     * The guardian among $guardianIds whose current child the student is (currentChildren), or null.
     *
     * @param  list<string>  $guardianIds
     */
    public static function guardianOf(string $studentId, array $guardianIds): ?string
    {
        $id = GuardianStudent::query()->current()
            ->where('student_id', $studentId)
            ->whereIn('guardian_id', $guardianIds)
            ->whereIn('student_id', self::currentChildren($guardianIds))
            ->orderBy('guardian_id')
            ->value('guardian_id');

        return is_string($id) ? $id : null;
    }

    /**
     * The ids of the students whose current section (this year's active enrolment, its open placement) has $staffId
     * as its class facilitator.
     *
     * @return Builder<Student>
     */
    private static function studentsOfClassFacilitator(string $staffId): Builder
    {
        return Student::query()->select('students.id')
            ->whereHas('currentEnrolment', fn (Builder $enrolment) => $enrolment->where('status', EnrolmentStatus::Active)
                ->whereHas('currentPlacement.section', fn (Builder $section) => $section->where('class_facilitator_staff_id', $staffId)));
    }

    /**
     * The students linked now to one of $guardianIds and still at the school.
     *
     * @param  list<string>  $guardianIds
     * @return Builder<Student>
     */
    private static function currentChildren(array $guardianIds): Builder
    {
        return Student::query()->select('students.id')
            ->where('students.status', StudentStatus::Active)
            ->whereIn('students.id', GuardianStudent::query()->current()->whereIn('guardian_id', $guardianIds)->select('student_id'));
    }
}

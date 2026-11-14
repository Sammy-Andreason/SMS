<?php

declare(strict_types=1);

namespace App\Modules\People\Authorization;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\SectionStatus;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Who may see a student's health and support answers (owner decision O21, ARCHITECTURE 3.15), and the one way to
 * read them, which is audited; the answers themselves are never logged.
 *
 * canView: holders of people.student.health.view (school admin, principal), and the class facilitator of the
 * student's section on today's placement (a move, joining or leaving dated ahead counts only from its day). Decided
 * on the request's AccessContext, for the signed-in user it was resolved for.
 */
final readonly class HealthAccess
{
    public const string PERMISSION = 'people.student.health.view';

    public const string VIEWED = 'people.student.health.viewed';

    public function __construct(
        private CurrentSchool $current,
        private AuditWriter $audit,
        private SchoolClock $clock,
    ) {}

    /**
     * Whether the signed-in user sees every student's health information here (holds the permission). For a
     * student not saved yet (the add form), where there is no placement to decide by and nothing stored to read.
     */
    public function seesEveryStudent(): bool
    {
        $access = AccessContext::current();

        return $access !== null && $access->userId === Auth::id() && $this->current->id() !== null && $access->can(self::PERMISSION);
    }

    public function canView(Student $student): bool
    {
        return $this->viewableAmong([$student]) !== [];
    }

    /**
     * Which of $students the signed-in user may see health information for, by id, in at most one query: every one
     * of this school's for a holder of the permission; for a class facilitator, those placed today in a section they
     * class-facilitate. canView is this for one student, so a list (the allergy badge) and a page decide alike.
     *
     * @param  iterable<Student>  $students
     * @return array<string, true>
     */
    public function viewableAmong(iterable $students): array
    {
        $access = AccessContext::current();
        $school = $this->current->id();

        // The context answers only for the user it was resolved for, as the permission gates do.
        if ($access === null || $access->userId !== Auth::id() || $school === null) {
            return [];
        }

        $ids = [];
        foreach ($students as $student) {
            if ($student->school_id === $school) {
                $ids[$student->id] = true;
            }
        }

        if ($ids === [] || $access->can(self::PERMISSION)) {
            return $ids;
        }

        if ($access->staffId === null || ! $access->can('people.student.view')) {
            return [];
        }

        $staffId = $access->staffId;
        $placed = Enrolment::query()
            ->whereIn('student_id', array_keys($ids))
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('placements', fn (Builder $placement) => $placement
                ->coveringDate($this->clock->today())
                ->whereHas('section', fn (Builder $section) => $section
                    ->where('class_facilitator_staff_id', $staffId)
                    ->where('status', '!=', SectionStatus::Void)
                    ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))))
            ->pluck('student_id');

        $viewable = [];
        foreach ($placed as $id) {
            if (is_string($id)) {
                $viewable[$id] = true;
            }
        }

        return $viewable;
    }

    /**
     * The student's health answers by definition key (definitions with none left out). Refused unless canView;
     * audited as VIEWED before anything is decrypted.
     *
     * @return array<string, array<string, array<string, string|list<string>>>>
     *
     * @throws AuthorizationException
     */
    public function read(Student $student): array
    {
        if (! $this->canView($student)) {
            throw new AuthorizationException;
        }

        $this->audit->record(self::VIEWED, $student);

        $answers = [];
        $responses = StudentQuestionnaire::query()
            ->where('student_id', $student->id)
            ->whereNotNull('health_answers')
            ->orderBy('definition')
            ->get(['definition', 'health_answers']);

        foreach ($responses as $response) {
            $answers[$response->definition] = $response->health_answers ?? [];
        }

        return $answers;
    }
}

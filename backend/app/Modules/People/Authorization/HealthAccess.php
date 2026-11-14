<?php

declare(strict_types=1);

namespace App\Modules\People\Authorization;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\EnrolmentPlacement;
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
 * read them.
 *
 * canView is true for whoever holds people.student.health.view in the school (the school admin and the principal),
 * and for a staff member who may view students and is the class facilitator of the student's section today: the
 * section of the student's placement that covers the school's today (started, and not ended before today), in an
 * enrolment that is not void, in a section that is not void, in the school's current year. Being a facilitator is not enough on its own; nor is having once been the class
 * facilitator. Decided on the request's AccessContext, for the signed-in user it was resolved for; otherwise false.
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

    public function canView(Student $student): bool
    {
        $access = AccessContext::current();

        // The context answers only for the user it was resolved for, as the permission gates do.
        if ($access === null || $access->userId !== Auth::id() || $this->current->id() !== $student->school_id) {
            return false;
        }

        if ($access->can(self::PERMISSION)) {
            return true;
        }

        if ($access->staffId === null || ! $access->can('people.student.view')) {
            return false;
        }

        $today = $this->clock->today()->toDateString();

        // Today's placement: a move, a joining or a leaving dated ahead does not count before its day.
        return EnrolmentPlacement::query()
            ->where('starts_on', '<=', $today)
            ->where(fn (Builder $placement) => $placement->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->whereHas('enrolment', fn (Builder $enrolment) => $enrolment
                ->where('student_id', $student->id)
                ->where('status', '!=', EnrolmentStatus::Void))
            ->whereHas('section', fn (Builder $section) => $section
                ->where('class_facilitator_staff_id', $access->staffId)
                ->where('status', '!=', SectionStatus::Void)
                ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current)))
            ->exists();
    }

    /**
     * The student's health answers, by questionnaire definition key (section => question => answer; a
     * definition with none is left out). Refused unless canView; every read is audited as VIEWED on the student,
     * before anything is decrypted.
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
        foreach (StudentQuestionnaire::query()->where('student_id', $student->id)->orderBy('definition')->get() as $response) {
            if ($response->health_answers !== null) {
                $answers[$response->definition] = $response->health_answers;
            }
        }

        return $answers;
    }
}

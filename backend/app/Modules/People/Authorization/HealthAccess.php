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

    /**
     * Whether the signed-in user may see $student's health information: any of this school's students for a holder
     * of the permission; for a class facilitator, a student placed today in a section they class-facilitate. (The
     * allergy badge is not this: it shows to every viewer, O25.)
     */
    public function canView(Student $student): bool
    {
        $access = AccessContext::current();

        // The context answers only for the user it was resolved for, as the permission gates do.
        if ($access === null || $access->userId !== Auth::id() || $student->school_id !== $this->current->id()) {
            return false;
        }

        if ($access->can(self::PERMISSION)) {
            return true;
        }

        if ($access->staffId === null || ! $access->can('people.student.view')) {
            return false;
        }

        $staffId = $access->staffId;

        return Enrolment::query()
            ->where('student_id', $student->id)
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('placements', fn (Builder $placement) => $placement
                ->coveringDate($this->clock->today())
                ->whereHas('section', fn (Builder $section) => $section
                    ->where('class_facilitator_staff_id', $staffId)
                    ->where('status', '!=', SectionStatus::Void)
                    ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))))
            ->exists();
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

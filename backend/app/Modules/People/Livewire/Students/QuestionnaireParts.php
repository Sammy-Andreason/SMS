<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Students;

use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Questionnaires\Sensitivity;

/**
 * The student's questionnaire (ARCHITECTURE 3.15, owner decision O21) in its three parts, for the add form's step,
 * the edit form's tab and the student page's tab, so all three show the same questions by the same rules. The
 * questions come from the current definition, never from the screen's state.
 *
 * Who sees which part:
 *  - Health and support: HealthAccess (school admin, principal, the student's class facilitator; for a student
 *    not saved yet, those who see every student's). Its stored answers are read only through HealthAccess::read,
 *    which audits, and only when the viewer opens the part.
 *  - Partnership: holders of PARTNERSHIP (school admin and principal).
 *  - Child profile: anyone who may view the student.
 *
 * What is saved is built from the definition and the parts the viewer may see (QuestionnaireView), so a value the
 * browser sets for a part it was not shown is never sent to SaveQuestionnaire (which would otherwise save it, or,
 * being blank, remove a stored answer).
 */
trait QuestionnaireParts
{
    /** The partnership part's permission (school admin and principal). */
    public const string PARTNERSHIP = 'people.student.partnership.view';

    /**
     * The parts other than health that the signed-in user may see (Child profile always: they view the student).
     *
     * @return list<Sensitivity>
     */
    protected function answerParts(): array
    {
        return $this->may(self::PARTNERSHIP) ? [Sensitivity::Partnership, Sensitivity::Profile] : [Sensitivity::Profile];
    }

    /** Whether the signed-in user may see the health part: of $student, or of a student being added (null). */
    protected static function mayHealth(?Student $student): bool
    {
        $access = app(HealthAccess::class);

        return $student === null ? $access->seesEveryStudent() : $access->canView($student);
    }

    /**
     * The student's response to the current definition, without its health answers (those only via HealthAccess).
     */
    protected static function storedResponse(string $studentId): ?StudentQuestionnaire
    {
        return StudentQuestionnaire::query()->where('student_id', $studentId)->where('definition', Definition::current()->key())
            ->first(['id', 'school_id', 'student_id', 'definition', 'answers', 'completed_on', 'acknowledged_by', 'acknowledged_on']);
    }
}

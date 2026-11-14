<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Admission;
use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\Models\Student;
use App\Modules\People\NestedFieldError;
use App\Modules\People\Questionnaires\Definition;
use App\Modules\People\Support\CheckedRollback;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Adds a student from the add-student form (PRD 6.1b), all or nothing: SaveStudent, SaveStudentGuardians (the
 * three slots, with O8's confirmation of a reused guardian), SaveEmergencyContacts, EnrolStudent and, when the
 * questionnaire was filled in, SaveQuestionnaire, in one transaction. Any refusal rolls every part back.
 *
 * check() runs the same Actions on the parts gathered so far and always rolls back: each step of the form is
 * checked by the rules that will save it (uniqueness, contacts, a reused guardian), never a copy of them, and
 * nothing is kept until handle().
 *
 * Refusals are FieldErrors on the part's field: `student.{field}`, `guardians.{slot}.{field}` (or
 * GuardianReuseToConfirm), `emergency_contacts...`, `enrolment.{section_id|joined_on}`, `questionnaire.{field}`.
 */
final readonly class AdmitStudent
{
    public function __construct(
        private CurrentSchool $current,
        private SaveStudent $saveStudent,
        private SaveStudentGuardians $saveGuardians,
        private SaveEmergencyContacts $saveEmergencyContacts,
        private EnrolStudent $enrolStudent,
        private SaveQuestionnaire $saveQuestionnaire,
    ) {}

    public function handle(Admission $admission): Student
    {
        $this->current->require();

        return DB::transaction(fn (): Student => $this->admit(new Admission(
            $admission->student, $admission->guardians ?? [], $admission->primary, $admission->confirmed,
            $admission->emergencyContacts ?? [], true, $admission->section, $admission->joinedOn, $admission->answers,
            $admission->answerDetails,
        )));
    }

    /** Runs the parts given, as handle() would, then rolls everything back. Throws the refusal handle() would. */
    public function check(Admission $admission): void
    {
        $this->current->require();

        try {
            DB::transaction(function () use ($admission): never {
                $this->admit($admission);

                throw new CheckedRollback;
            });
        } catch (CheckedRollback) {
            // Checked, and nothing kept.
        }
    }

    private function admit(Admission $admission): Student
    {
        $student = self::part('student', fn (): Student => $this->saveStudent->handle($admission->student));

        if ($admission->guardians !== null) {
            $this->saveGuardians->handle($student, $admission->guardians, $admission->primary, $admission->confirmed);
        }

        if ($admission->emergencyContacts !== null) {
            // At admission at least one (the paper form has its slot); an edit may later empty the set.
            if ($admission->emergencyContacts === []) {
                throw new FieldError('emergency_contacts', 'people.emergency_contact.required');
            }

            $this->saveEmergencyContacts->handle($student, $admission->emergencyContacts);
        }

        if ($admission->enrolment) {
            $section = $admission->section ?? throw new FieldError('enrolment.section_id', 'people.admission.section_required');
            $on = FieldInput::date($admission->joinedOn, new FieldError('enrolment.joined_on', 'people.admission.joined_on_invalid'))
                ?? throw new FieldError('enrolment.joined_on', 'people.admission.joined_on_required');

            self::part('enrolment', fn () => $this->enrolStudent->handle($student, $section, CarbonImmutable::parse($on)));
        }

        // The questionnaire may be skipped (filled in later from its tab): nothing given starts no response.
        if ($admission->answers !== null && ($admission->answers !== [] || $admission->answerDetails !== [])) {
            $answers = $admission->answers;
            self::part('questionnaire', fn () => $this->saveQuestionnaire->handle($student, Definition::current()->key(), $answers, $admission->answerDetails));
        }

        return $student;
    }

    /**
     * Runs one part's Action; its FieldError comes back with the part's prefix.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $action
     * @return TResult
     */
    private static function part(string $part, \Closure $action): mixed
    {
        try {
            return $action();
        } catch (GuardianReuseToConfirm|NestedFieldError $e) {
            throw $e;
        } catch (FieldError $e) {
            throw NestedFieldError::in($part, $e);
        }
    }
}

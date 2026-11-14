<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\SaveStudentGuardians;
use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * Saves one validated import row through the Actions the add-student form uses, inside the commit's transaction:
 * SaveStudent, then SaveStudentGuardians (guardian 1 and 2 in the slots their relation names, guardian 1 the
 * primary), then EnrolStudent into the row's section from $on. Every rule is the Actions' own. Not AdmitStudent:
 * it needs an emergency contact, which the template has no column for, and it stops for O8's confirmation.
 *
 * The import reuses a guardian the school already has by phone or email without asking (ruling for Task 16: the
 * screen cannot confirm per row; its summary says how many are reused): SaveStudentGuardians' confirmation is
 * answered with the guardian it names, and the slots are saved again.
 *
 * A refusal is a RowRefused naming the row's column.
 */
final readonly class StudentRowImporter
{
    public function __construct(
        private SaveStudent $saveStudent,
        private SaveStudentGuardians $saveGuardians,
        private EnrolStudent $enrolStudent,
    ) {}

    public function import(ImportRow $row, ?Section $section, CarbonImmutable $on): Student
    {
        if ($section === null) {
            throw new RowRefused($row->number, (string) __('people.import.error.unknown_section', ['class' => $row->get('class'), 'section' => $row->get('section')]));
        }

        try {
            $student = $this->saveStudent->handle($row->student());
            $this->guardians($row, $student);
            $this->enrolStudent->handle($student, $section, $on);
        } catch (FieldError $e) {
            throw new RowRefused($row->number, StudentRowValidator::invalid($row->columnFor($e->field), $e->messageKey));
        }

        return $student;
    }

    private function guardians(ImportRow $row, Student $student): void
    {
        $slots = [];
        $primary = null;
        foreach ($row->guardians() as $guardian) {
            $role = $guardian['role'] ?? throw new FieldError("guardians.guardian{$guardian['number']}", 'people.guardian.slot_invalid');
            $slots[$role->value] = $guardian['fields'];
            $primary ??= $role->value;
        }

        if ($slots === []) {
            return;
        }

        // Each reused guardian is agreed to once; a slot asking again is a refusal like any other.
        $confirmed = [];
        while (true) {
            try {
                $this->saveGuardians->handle($student, $slots, $primary, $confirmed);

                return;
            } catch (GuardianReuseToConfirm $e) {
                if (isset($confirmed[$e->role->value])) {
                    throw $e;
                }

                $confirmed[$e->role->value] = $e->guardianId;
            }
        }
    }
}

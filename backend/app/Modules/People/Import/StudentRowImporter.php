<?php

declare(strict_types=1);

namespace App\Modules\People\Import;

use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\SaveStudentGuardians;
use App\Modules\People\GuardianReuse;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * Saves one validated import row through the Actions the add-student form uses, inside the commit's transaction:
 * SaveStudent, SaveStudentGuardians (the Father, Mother and Guardian slots as the template's columns give them;
 * the primary guardian is the first of them, in that order, with a phone or email), SaveEmergencyContacts when the
 * row has one, then EnrolStudent into the row's section from $on. Every rule is the Actions' own.
 *
 * Not AdmitStudent, which composes the same Actions: it refuses an admission without an emergency contact, which
 * the import does not require (owner ruling, 2026-11-15), and its O8 confirmation would re-run the whole admission
 * per reused guardian.
 *
 * The import reuses a guardian the school already has by phone, email or CID without asking (ruling for Task 16:
 * the screen cannot confirm per row; its summary says how many are reused): GuardianReuse::Accept.
 *
 * A refusal is a RowRefused naming the row's column.
 */
final readonly class StudentRowImporter
{
    public function __construct(
        private SaveStudent $saveStudent,
        private SaveStudentGuardians $saveGuardians,
        private SaveEmergencyContacts $saveEmergencyContacts,
        private EnrolStudent $enrolStudent,
    ) {}

    public function import(ImportRow $row, ?Section $section, CarbonImmutable $on): Student
    {
        if ($section === null) {
            throw new RowRefused($row->number, (string) __('people.import.error.unknown_section'));
        }

        try {
            $student = $this->saveStudent->handle($row->student());
            $this->guardians($row, $student);

            $emergency = $row->emergency();
            if ($emergency !== null) {
                $this->saveEmergencyContacts->handle($student, [$emergency]);
            }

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
            $slots[$guardian['role']->value] = $guardian['fields'];

            if ($primary === null && ($guardian['fields']['phone'] !== '' || $guardian['fields']['email'] !== '')) {
                $primary = $guardian['role']->value;
            }
        }

        if ($slots !== []) {
            $this->saveGuardians->handle($student, $slots, $primary ?? array_key_first($slots), [], GuardianReuse::Accept);
        }
    }
}

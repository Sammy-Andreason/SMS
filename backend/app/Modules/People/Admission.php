<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Modules\School\Models\Section;

/**
 * What the add-student form has gathered (PRD 6.1b, the paper form's steps), for AdmitStudent. A part that is
 * null has not been reached yet: AdmitStudent::check() leaves it out, handle() refuses it where it is required.
 *
 *  - $student: SaveStudent's fields;
 *  - $guardians: slot (father, mother, guardian) => SaveStudentGuardians' fields, only the slots filled in;
 *    $primary is the primary guardian's slot, $confirmed the reused guardians agreed to (O8), slot => id;
 *  - $emergencyContacts: SaveEmergencyContacts' list (at least one at admission);
 *  - $section and $joinedOn: the enrolment (the date as typed: it must fall within the section's year);
 *  - $answers: SaveQuestionnaire's answers for the current questionnaire, [] or null when skipped, and
 *    $answerDetails its response's own fields (completed_on, acknowledged_by, acknowledged_on).
 */
final readonly class Admission
{
    /**
     * @param  array<string, mixed>  $student
     * @param  array<array-key, mixed>|null  $guardians
     * @param  array<array-key, mixed>  $confirmed
     * @param  array<mixed>|null  $emergencyContacts
     * @param  array<array-key, mixed>|null  $answers
     * @param  array<string, mixed>  $answerDetails
     */
    public function __construct(
        public array $student,
        public ?array $guardians = null,
        public ?string $primary = null,
        public array $confirmed = [],
        public ?array $emergencyContacts = null,
        public bool $enrolment = false,
        public ?Section $section = null,
        public mixed $joinedOn = null,
        public ?array $answers = null,
        public array $answerDetails = [],
    ) {}

    /** Every part as reached, for the save: a part not given is empty, and the enrolment is required. */
    public function forSave(): self
    {
        return new self(
            student: $this->student,
            guardians: $this->guardians ?? [],
            primary: $this->primary,
            confirmed: $this->confirmed,
            emergencyContacts: $this->emergencyContacts ?? [],
            enrolment: true,
            section: $this->section,
            joinedOn: $this->joinedOn,
            answers: $this->answers,
            answerDetails: $this->answerDetails,
        );
    }
}

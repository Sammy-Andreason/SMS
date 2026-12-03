<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Makes $guardian a guardian of $student in the current school; linking the same pair again changes nothing but
 * what is given. Both must be of this school (the composite foreign keys refuse otherwise). Only current links count
 * (Task 22): a pair whose link was ended (UnlinkGuardian) gets a new link, and the ended one stays as history; a
 * slot or a primary place an ended link held is free.
 *
 *  - $isPrimary: left as it is when null (false on a new link). A student has at most one primary guardian: making
 *    this one primary makes the student's previous primary guardian not primary, in the same transaction;
 *  - $role: the guardian's slot on the student's form, Father, Mother or Guardian (owner decision O22), each held by
 *    one guardian per student: a slot another guardian of the student holds is refused (FieldError on role). Left
 *    as it is when null;
 *  - $relationship: how the person is related to the student (the Guardian slot's "relationship to student"),
 *    trimmed, at most 255 characters. Left as it is when null; blank clears it.
 *
 * The student's row is locked first (Student::lockForRelatedWrite), whatever is given: two links, or a link and an
 * unlink, on one student take turns, so a slot or primary place is never read as taken by a link ending meanwhile.
 */
final readonly class LinkGuardian
{
    /** The partial unique index behind "one guardian per slot" (2026_11_20_000003). */
    public const string ROLE_INDEX = 'guardian_students_school_id_student_id_role_unique';

    public function __construct(private CurrentSchool $current) {}

    public function handle(Guardian $guardian, Student $student, ?bool $isPrimary = null, ?GuardianRole $role = null, ?string $relationship = null): GuardianStudent
    {
        $this->current->require();

        // [value] when given (blank clears it), null to leave it as it is.
        $relationship = $relationship === null ? null : [FieldInput::text($relationship, new FieldError('relationship', 'people.guardian.relationship_invalid'))];

        try {
            return $this->link($guardian, $student, $isPrimary, $role, $relationship);
        } catch (UniqueConstraintViolationException $e) {
            if (Violation::is($e, self::ROLE_INDEX)) {
                // Another guardian took the slot between our check and our write.
                throw new FieldError('role', 'people.guardian.role_taken');
            }

            // The same pair was linked at the same moment; it exists now.
            return $this->link($guardian, $student, $isPrimary, $role, $relationship);
        }
    }

    /**
     * @param  array{0: string|null}|null  $relationship
     */
    private function link(Guardian $guardian, Student $student, ?bool $isPrimary, ?GuardianRole $role, ?array $relationship): GuardianStudent
    {
        return DB::transaction(function () use ($guardian, $student, $isPrimary, $role, $relationship): GuardianStudent {
            Student::lockForRelatedWrite($student->id);
            $link = GuardianStudent::query()->current()->firstOrNew(['guardian_id' => $guardian->id, 'student_id' => $student->id]);

            if ($role !== null) {
                $taken = GuardianStudent::query()->current()
                    ->where('student_id', $student->id)
                    ->where('role', $role)
                    ->where('guardian_id', '!=', $guardian->id)
                    ->exists();

                if ($taken) {
                    throw new FieldError('role', 'people.guardian.role_taken');
                }

                $link->role = $role;
            }

            if ($relationship !== null) {
                $link->relationship = $relationship[0];
            }

            if ($isPrimary === true) {
                // One primary guardian per student (the index is the backstop): two links made primary at once take
                // turns on the student's row, and the one before is no longer primary (audited).
                foreach (GuardianStudent::query()->current()->where('student_id', $student->id)->where('is_primary', true)->where('guardian_id', '!=', $guardian->id)->get() as $before) {
                    $before->fill(['is_primary' => false])->save();
                }
            }

            if ($isPrimary !== null || ! $link->exists) {
                $link->is_primary = $isPrimary ?? false;
            }

            $link->save();

            return $link;
        });
    }
}

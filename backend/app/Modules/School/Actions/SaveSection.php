<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Contracts\ClassFacilitators;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates or updates a section (a class in one academic year) of the current school. Keys of $data (each
 * optional on update):
 *  - academic_year_id, class_id: required on create, must be the school's own (a year that is not closed, a class
 *    that is not archived), and fixed from then on: students
 *    are placed in the section as a section of that year and class, so a change is refused (FieldError; the
 *    database refuses it too). A mistaken section is voided (VoidSection) and created again;
 *  - name: required on create, unique within the class and year;
 *  - class_facilitator_staff_id: a staff member of this school who is not archived (asked through the
 *    ClassFacilitators contract, which People answers), or null for none; the section's current facilitator may
 *    stay even if archived since. The database's composite foreign key is the backstop for another school's
 *    staff; it comes back as the same FieldError.
 * A section of a closed year is changed by a school admin only (owner decision O18; ClosedYearSections).
 * A voided section is never edited again (FieldError on section_id), decided on the section as stored; its name is
 * free for a new section of the same class and year.
 */
final readonly class SaveSection
{
    public function __construct(
        private CurrentSchool $current,
        private ClassFacilitators $facilitators,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Section $section = null): Section
    {
        $this->current->require();

        $section ??= new Section;
        $attributes = [];

        if ($section->exists) {
            // Sending the value the section already has is not a change.
            if (array_key_exists('academic_year_id', $data) && $data['academic_year_id'] !== $section->academic_year_id) {
                throw new FieldError('academic_year_id', 'school.section.year_fixed');
            }

            if (array_key_exists('class_id', $data) && $data['class_id'] !== $section->class_id) {
                throw new FieldError('class_id', 'school.section.class_fixed');
            }
        } else {
            $id = $data['academic_year_id'] ?? null;
            $year = is_string($id) && Str::isUuid($id) ? AcademicYear::query()->find($id) : null;
            $year ?? throw new FieldError('academic_year_id', 'school.section.year_invalid');
            if (! AcademicYear::query()->open()->whereKey($year->id)->exists()) {
                throw new FieldError('academic_year_id', 'school.section.year_closed');
            }
            $attributes['academic_year_id'] = $year->id;

            $id = $data['class_id'] ?? null;
            $class = is_string($id) && Str::isUuid($id) ? SchoolClass::query()->find($id) : null;
            $class ?? throw new FieldError('class_id', 'school.section.class_invalid');
            if (! SchoolClass::query()->active()->whereKey($class->id)->exists()) {
                throw new FieldError('class_id', 'school.section.class_archived');
            }
            $attributes['class_id'] = $class->id;
        }

        if (array_key_exists('name', $data) || ! $section->exists) {
            $required = new FieldError('name', 'school.section.name_required');
            $attributes['name'] = FieldInput::text($data['name'] ?? null, $required) ?? throw $required;
        }

        // Parsed here; whether it may be chosen is decided on the stored row, inside the transaction.
        $facilitator = false;
        if (array_key_exists('class_facilitator_staff_id', $data)) {
            $staffId = $data['class_facilitator_staff_id'];
            $facilitator = match (true) {
                $staffId === null, $staffId === '' => null,
                is_string($staffId) && Str::isUuid($staffId) => $staffId,
                default => throw new FieldError('class_facilitator_staff_id', 'school.section.facilitator_invalid'),
            };
        }

        try {
            return DB::transaction(function () use ($section, $attributes, $facilitator): Section {
                // VoidSection locks the row; this waits for it and decides on what it wrote.
                $stored = $section->exists ? Section::query()->whereKey($section->id)->lockForUpdate()->first() : null;
                if ($section->exists && $stored?->status !== SectionStatus::Active) {
                    throw new FieldError('section_id', 'school.section.void');
                }

                if ($stored !== null) {
                    ClosedYearSections::assertEditable($stored);
                }

                if ($facilitator !== false) {
                    $attributes['class_facilitator_staff_id'] = match (true) {
                        $facilitator === null => null,
                        // The facilitator the section has as stored stays, even if archived since (never the
                        // caller's copy of the model, which may be dirty or stale).
                        $stored !== null && $facilitator === $stored->class_facilitator_staff_id => $facilitator,
                        // An archived staff member answers like an unknown id: the same field error.
                        $this->facilitators->isChoosable($facilitator) => $facilitator,
                        default => throw new FieldError('class_facilitator_staff_id', 'school.section.facilitator_invalid'),
                    };
                }

                $section->fill($attributes)->save();

                return $section;
            });
        } catch (UniqueConstraintViolationException) {
            // The only unique index a save can hit is the name's among the sections that are not void.
            throw new FieldError('name', 'school.section.name_taken');
        } catch (QueryException $e) {
            throw self::fieldErrorFor(Violation::constraint($e)) ?? $e;
        }
    }

    /**
     * The field a foreign key of sections speaks for. The facilitator's is the only check the database makes
     * alone (the staff member is not in this school, or does not exist); the year's and the class's fire only
     * when the row was removed between this Action's check and its insert.
     */
    public static function fieldErrorFor(?string $constraint): ?FieldError
    {
        return match ($constraint) {
            'sections_school_id_class_facilitator_staff_id_foreign' => new FieldError('class_facilitator_staff_id', 'school.section.facilitator_invalid'),
            'sections_school_id_academic_year_id_foreign' => new FieldError('academic_year_id', 'school.section.year_invalid'),
            'sections_school_id_class_id_foreign' => new FieldError('class_id', 'school.section.class_invalid'),
            default => null,
        };
    }
}

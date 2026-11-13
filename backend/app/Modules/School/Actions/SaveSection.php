<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates or updates a section (a class in one academic year) of the current school. Keys of $data (each
 * optional on update):
 *  - academic_year_id, class_id: required on create, must be the school's own;
 *  - name: required on create, unique within the class and year;
 *  - class_facilitator_staff_id: a staff member of this school, or null for none. School keeps staff out of
 *    its imports (People is another module), so the database's composite foreign key is what refuses a
 *    staff member from another school; it comes back as a FieldError here.
 */
final readonly class SaveSection
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Section $section = null): Section
    {
        $this->current->require();

        $section ??= new Section;
        $attributes = [];

        if (array_key_exists('academic_year_id', $data) || ! $section->exists) {
            $id = $data['academic_year_id'] ?? null;
            $attributes['academic_year_id'] = is_string($id) && Str::isUuid($id) && AcademicYear::query()->whereKey($id)->exists()
                ? $id : throw new FieldError('academic_year_id', 'school.section.year_invalid');
        }

        if (array_key_exists('class_id', $data) || ! $section->exists) {
            $id = $data['class_id'] ?? null;
            $attributes['class_id'] = is_string($id) && Str::isUuid($id) && SchoolClass::query()->whereKey($id)->exists()
                ? $id : throw new FieldError('class_id', 'school.section.class_invalid');
        }

        if (array_key_exists('name', $data) || ! $section->exists) {
            $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
            $attributes['name'] = $name !== '' ? $name : throw new FieldError('name', 'school.section.name_required');
        }

        if (array_key_exists('class_facilitator_staff_id', $data)) {
            $staffId = $data['class_facilitator_staff_id'];
            $attributes['class_facilitator_staff_id'] = match (true) {
                $staffId === null, $staffId === '' => null,
                is_string($staffId) && Str::isUuid($staffId) => $staffId,
                default => throw new FieldError('class_facilitator_staff_id', 'school.section.facilitator_invalid'),
            };
        }

        try {
            return DB::transaction(function () use ($section, $attributes): Section {
                $section->fill($attributes)->save();

                return $section;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('name', 'school.section.name_taken');
        } catch (QueryException $e) {
            // 23503 is a foreign key violation: the staff member is not in this school (or does not exist).
            if ($e->getCode() === '23503') {
                throw new FieldError('class_facilitator_staff_id', 'school.section.facilitator_invalid');
            }

            throw $e;
        }
    }
}

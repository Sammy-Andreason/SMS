<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates an academic year of the current school. A new year is upcoming; its status only moves
 * through MakeYearCurrent. Keys of $data (each optional on update):
 *  - name: required on create, unique within the school;
 *  - starts_on, ends_on: Y-m-d, required on create, ends_on after starts_on, and no overlap with another year.
 * Every refusal is a FieldError naming the field. The database enforces the same rules as a backstop.
 */
final readonly class SaveAcademicYear
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?AcademicYear $year = null): AcademicYear
    {
        $this->current->require();

        $year ??= new AcademicYear;
        $attributes = [];

        if (array_key_exists('name', $data) || ! $year->exists) {
            $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
            $attributes['name'] = $name !== '' ? $name : throw new FieldError('name', 'school.year.name_required');
        }

        foreach (['starts_on', 'ends_on'] as $field) {
            if (array_key_exists($field, $data) || ! $year->exists) {
                $attributes[$field] = self::date($data[$field] ?? null, $field);
            }
        }

        $starts = $attributes['starts_on'] ?? $year->starts_on->toDateString();
        $ends = $attributes['ends_on'] ?? $year->ends_on->toDateString();
        if ($ends <= $starts) {
            throw new FieldError('ends_on', 'school.year.ends_before_start');
        }

        try {
            return DB::transaction(function () use ($year, $attributes, $starts, $ends): AcademicYear {
                $overlaps = AcademicYear::query()->whereKeyNot($year->getKey())
                    ->where('starts_on', '<=', $ends)->where('ends_on', '>=', $starts)->exists();
                if ($overlaps) {
                    throw new FieldError('starts_on', 'school.year.overlaps');
                }

                if (! $year->exists) {
                    $attributes['status'] = AcademicYearStatus::Upcoming;
                }

                $year->fill($attributes)->save();

                return $year;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('name', 'school.year.name_taken');
        } catch (QueryException $e) {
            // Two saves checked at the same moment; the exclusion constraint let only one through.
            if ($e->getCode() === '23P01') {
                throw new FieldError('starts_on', 'school.year.overlaps');
            }

            throw $e;
        }
    }

    private static function date(mixed $value, string $field): string
    {
        if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return Carbon::parse($value)->toDateString();
        }

        throw new FieldError($field, 'school.year.date_invalid');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\SchoolClass;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a permanent class of the current school. Keys of $data (each optional on update):
 *  - name: required on create, unique within the school;
 *  - position: whole number from 0, the display order (ELC, PP, I ... XII); required on create;
 *  - archived: true archives the class (keeping the first date), false brings it back.
 */
final readonly class SaveClass
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?SchoolClass $class = null): SchoolClass
    {
        $this->current->require();

        $class ??= new SchoolClass;
        $attributes = [];

        if (array_key_exists('name', $data) || ! $class->exists) {
            $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
            $attributes['name'] = $name !== '' ? $name : throw new FieldError('name', 'school.class.name_required');
        }

        if (array_key_exists('position', $data) || ! $class->exists) {
            $position = $data['position'] ?? null;
            if (is_string($position) && preg_match('/^\d{1,4}$/', $position) === 1) {
                $position = (int) $position;
            }
            $attributes['position'] = is_int($position) && $position >= 0 && $position <= 9999
                ? $position
                : throw new FieldError('position', 'school.class.position_invalid');
        }

        if (array_key_exists('archived', $data)) {
            $attributes['archived_at'] = $data['archived'] === true ? ($class->archived_at ?? now()) : null;
        }

        try {
            return DB::transaction(function () use ($class, $attributes): SchoolClass {
                $class->fill($attributes)->save();

                return $class;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('name', 'school.class.name_taken');
        }
    }
}

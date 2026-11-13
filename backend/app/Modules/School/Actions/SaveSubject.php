<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\Subject;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a subject of the current school. Keys of $data (each optional on update):
 *  - name: required on create, unique within the school;
 *  - code: the school's short code, blank means none;
 *  - archived: true archives the subject (keeping the first date), false brings it back.
 */
final readonly class SaveSubject
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?Subject $subject = null): Subject
    {
        $this->current->require();

        $subject ??= new Subject;
        $attributes = [];

        if (array_key_exists('name', $data) || ! $subject->exists) {
            $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
            $attributes['name'] = $name !== '' ? $name : throw new FieldError('name', 'school.subject.name_required');
        }

        if (array_key_exists('code', $data)) {
            $code = $data['code'];
            if ($code !== null && ! is_string($code)) {
                throw new FieldError('code', 'school.subject.code_invalid');
            }
            $code = $code === null ? '' : trim($code);
            $attributes['code'] = $code === '' ? null : $code;
        }

        if (array_key_exists('archived', $data)) {
            $attributes['archived_at'] = $data['archived'] === true ? ($subject->archived_at ?? now()) : null;
        }

        try {
            return DB::transaction(function () use ($subject, $attributes): Subject {
                $subject->fill($attributes)->save();

                return $subject;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('name', 'school.subject.name_taken');
        }
    }
}

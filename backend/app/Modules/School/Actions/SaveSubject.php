<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\Subject;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a subject of the current school. Keys of $data (each optional on update):
 *  - name: required on create, unique within the school;
 *  - code: the school's short code, blank means none;
 *  - archived: true archives the subject (keeping the first date), false brings it back; a form's '1' or 'true'
 *    counts as true, and anything that is not a boolean is refused.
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
            $required = new FieldError('name', 'school.subject.name_required');
            $attributes['name'] = FieldInput::text($data['name'] ?? null, $required) ?? throw $required;
        }

        if (array_key_exists('code', $data)) {
            $attributes['code'] = FieldInput::text($data['code'], new FieldError('code', 'school.subject.code_invalid'));
        }

        if (array_key_exists('archived', $data)) {
            $archived = FieldInput::bool($data['archived'], new FieldError('archived', 'school.subject.archived_invalid'));
            $attributes['archived_at'] = $archived ? ($subject->archived_at ?? now()) : null;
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

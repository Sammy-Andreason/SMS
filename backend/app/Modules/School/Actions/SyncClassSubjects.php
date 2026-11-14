<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Models\ClassSubject;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Subject;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sets exactly which subjects a class is taught, in one transaction. Duplicates in the list count once; a
 * subject that is not the school's own is refused (FieldError on subjects), and so is an archived subject the
 * class does not have yet (one it already has stays). Rows that stay are kept, so their
 * history is not rewritten; each removed row is deleted through the model so the audit records it.
 */
final readonly class SyncClassSubjects
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * Typed loosely on purpose: the ids come from a screen, and each is checked before any query.
     *
     * @param  array<mixed>  $subjectIds
     */
    public function handle(SchoolClass $class, array $subjectIds): void
    {
        $this->current->require();

        // A malformed id answers like an unknown one: nothing says whether any subject exists. Checked before
        // array_unique, which would raise a warning on a value that is not text.
        $wanted = [];
        foreach ($subjectIds as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new FieldError('subjects', 'school.class.subjects_invalid');
            }

            // In lower case, as the database stores a uuid: the comparisons below are with stored ids.
            $id = strtolower($id);
            $wanted[$id] = $id;
        }
        $wanted = array_values($wanted);

        DB::transaction(function () use ($class, $wanted): void {
            $subjects = Subject::query()->whereKey($wanted)->get();
            if ($subjects->count() !== count($wanted)) {
                throw new FieldError('subjects', 'school.class.subjects_invalid');
            }

            $existing = ClassSubject::query()->where('class_id', $class->id)->get();

            // An archived subject is not offered any more: a class that already has it keeps it, no class gains it.
            $linked = $existing->pluck('subject_id')->all();
            $choosable = Subject::query()->active()->whereKey($wanted)->pluck('id')->all();
            foreach ($wanted as $subjectId) {
                if (! in_array($subjectId, $choosable, true) && ! in_array($subjectId, $linked, true)) {
                    throw new FieldError('subjects', 'school.class.subject_archived');
                }
            }

            foreach ($existing as $row) {
                if (! in_array($row->subject_id, $wanted, true)) {
                    $row->delete();
                }
            }

            foreach ($wanted as $subjectId) {
                ClassSubject::query()->firstOrCreate(['class_id' => $class->id, 'subject_id' => $subjectId]);
            }
        });
    }
}

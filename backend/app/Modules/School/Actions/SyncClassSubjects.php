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
 * subject that is not the school's own is refused (FieldError on subjects). Rows that stay are kept, so their
 * history is not rewritten; each removed row is deleted through the model so the audit records it.
 */
final readonly class SyncClassSubjects
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<string>  $subjectIds
     */
    public function handle(SchoolClass $class, array $subjectIds): void
    {
        $this->current->require();

        $wanted = array_values(array_unique($subjectIds));

        // A malformed id answers like an unknown one: nothing says whether any subject exists.
        foreach ($wanted as $id) {
            if (! Str::isUuid($id)) {
                throw new FieldError('subjects', 'school.class.subjects_invalid');
            }
        }

        DB::transaction(function () use ($class, $wanted): void {
            if (Subject::query()->whereKey($wanted)->count() !== count($wanted)) {
                throw new FieldError('subjects', 'school.class.subjects_invalid');
            }

            foreach (ClassSubject::query()->where('class_id', $class->id)->get() as $row) {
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

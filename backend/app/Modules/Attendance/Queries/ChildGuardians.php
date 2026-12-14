<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;

/**
 * Whether the caller is a parent of a child, by the house's guardian access: one of the guardian records the caller
 * is bound to as a parent here (AccessContext::guardianIds, which already keeps only parents with a current child,
 * S150) with a current link to the student, who is still at the school (GuardianStudent::currentChild, as Discipline's
 * NoteVisibility reads it, M3).
 */
final readonly class ChildGuardians
{
    /**
     * The caller's guardian record currently linked to $student (the first by id when the caller holds two), or
     * 404 resource.not_found, as if the child did not exist.
     *
     * @throws Problem
     */
    public function require(AccessContext $access, Student $student): string
    {
        $id = $access->guardianIds === [] ? null : GuardianStudent::query()->currentChild()
            ->where('student_id', $student->id)
            ->whereIn('guardian_id', $access->guardianIds)
            ->orderBy('guardian_id')
            ->value('guardian_id');

        return is_string($id) ? $id : throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
    }
}

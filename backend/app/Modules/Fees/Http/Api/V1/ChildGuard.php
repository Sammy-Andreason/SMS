<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http\Api\V1;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Queries\ChildFees;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;

/**
 * The one check of every parent fees route under `children/{student}` (F3, F4): the student must have a current link
 * (not ended) to one of the caller's guardian records. Anyone else's child is a 404 `resource.not_found`, never a
 * 403, so a parent learns nothing about other children, not even that they exist.
 */
final class ChildGuard
{
    public static function check(Student $student): void
    {
        if (! in_array($student->id, self::children(), true)) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }
    }

    /**
     * The caller's current children here (ChildFees::childrenOf their guardian records): none without `fees.child.view`.
     *
     * @return list<string>
     */
    public static function children(): array
    {
        return ChildFees::childrenOf(AccessContext::require(FeesPermission::CHILD_VIEW)->guardianIds);
    }
}

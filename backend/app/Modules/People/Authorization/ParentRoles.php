<?php

declare(strict_types=1);

namespace App\Modules\People\Authorization;

use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\Contracts\ParentRoleSource;

/**
 * People's answer to the Platform's ParentRoleSource: a guardian is a parent while they have a current child here,
 * a link that has not ended (UnlinkGuardian) to a student whose status is active (S150; the rule
 * GuardiansWithoutEmail uses). A guardian whose only child has left keeps the binding but holds no parent role, so
 * no parent permission and no school in /me. One existence check on the partial "each pair once" index.
 */
final class ParentRoles implements ParentRoleSource
{
    public function isParent(string $guardianId): bool
    {
        return GuardianStudent::query()->current()->where('guardian_id', $guardianId)
            ->whereIn('student_id', Student::query()->where('status', StudentStatus::Active)->select('id'))
            ->exists();
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\People\Authorization;

use App\Modules\People\Models\GuardianStudent;
use App\Platform\Authorization\Contracts\ParentRoleSource;

/**
 * People's answer to the Platform's ParentRoleSource: a guardian is a parent while they have a link that has not
 * ended (UnlinkGuardian) to a student of this school. One existence check on the partial "each pair once" index.
 */
final class ParentRoles implements ParentRoleSource
{
    public function isParent(string $guardianId): bool
    {
        return GuardianStudent::query()->current()->where('guardian_id', $guardianId)->exists();
    }
}

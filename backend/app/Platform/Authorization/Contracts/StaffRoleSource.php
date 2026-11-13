<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Contracts;

use App\Platform\Authorization\Role;

/** The staff roles of one staff record in the current school. Bound by the People module. */
interface StaffRoleSource
{
    /**
     * @return list<Role> empty when the staff record is archived or not in the current school
     */
    public function rolesFor(string $staffId): array;
}

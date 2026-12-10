<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Contracts;

/** The school roles of one staff record in the current school. Bound by the People module. */
interface StaffRoleSource
{
    /**
     * The school_roles ids the staff record holds, built-in and custom alike.
     *
     * @return list<string> empty when the staff record is archived or not in the current school
     */
    public function roleIdsFor(string $staffId): array;
}

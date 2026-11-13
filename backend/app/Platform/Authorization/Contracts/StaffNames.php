<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Contracts;

/**
 * The name the current school has on its own staff record, for showing who is signed in. The school's record,
 * never the login's display name (which may have come from another school). Bound by the People module.
 */
interface StaffNames
{
    public function nameOf(string $staffId): ?string;
}

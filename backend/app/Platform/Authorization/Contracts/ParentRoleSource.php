<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Contracts;

/**
 * Whether a guardian record of the current school makes its bound user a parent there: only while the guardian has
 * a current link to a student of the school who has not left (controller ruling for Task 22 and S150, ARCHITECTURE
 * 3.12). Asked by
 * SchoolAccess on every request, so an ended link counts for nothing from the next request on, with no new sign-in.
 * Bound by the People module.
 */
interface ParentRoleSource
{
    /** False when the guardian has no current link to a student still at the school, or is not of the current school. */
    public function isParent(string $guardianId): bool;
}

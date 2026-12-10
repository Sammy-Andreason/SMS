<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Contracts;

/** Who holds the current school's roles: for the Roles list and the delete refusal (plan P11). Bound by the People module. */
interface RoleHolders
{
    /**
     * The number of non-archived staff holding each role.
     *
     * @return array<string, int> school_roles id => holders; a role nobody active holds is left out
     */
    public function activeCounts(): array;

    /** Whether any staff record holds the role, archived ones included (the delete refusal, ruling R9). */
    public function isHeld(string $roleId): bool;
}

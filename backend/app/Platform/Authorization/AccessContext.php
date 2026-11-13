<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

/**
 * What the signed-in user is in the current school, for this request only. Built by SchoolAccess and bound
 * in the container by ResolveSchool; never cached across requests.
 */
final readonly class AccessContext
{
    /**
     * @param  string  $userId  the user this was resolved for; the permission gates answer for nobody else
     * @param  list<Role>  $roles  in Role case order, no duplicates
     * @param  list<string>  $guardianIds  the guardian records the user is bound to
     */
    public function __construct(
        public string $userId,
        public array $roles,
        public ?string $staffId,
        public array $guardianIds,
        public ?string $studentId,
        private PermissionRegistry $permissions,
    ) {}

    public static function none(string $userId, PermissionRegistry $permissions): self
    {
        return new self($userId, [], null, [], null, $permissions);
    }

    public function hasAnyRole(): bool
    {
        return $this->roles !== [];
    }

    public function has(Role $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    /** Whether any of the user's roles here is granted the permission. */
    public function can(string $permission): bool
    {
        foreach ($this->roles as $role) {
            if ($this->permissions->allows($role, $permission)) {
                return true;
            }
        }

        return false;
    }
}

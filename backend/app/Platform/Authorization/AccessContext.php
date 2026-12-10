<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

/**
 * What the signed-in user is in the current school, for this request only. Built by SchoolAccess and bound
 * in the container by ResolveSchool; never cached across requests.
 */
final readonly class AccessContext
{
    /** @var array<string, true> the permissions held, looked up by can(); built once here */
    private array $granted;

    private bool $staff;

    /**
     * @param  string  $userId  the user this was resolved for; the permission gates answer for nobody else
     * @param  list<Role>  $roles  in Role case order, no duplicates: the built-in staff roles held, then Parent, Student,
     *                             Support (a custom school role is not a Role and is not listed)
     * @param  list<string>  $guardianIds  the guardian records the user is bound to that are a parent here: with a current
     *                                     (not ended) link to a student of the school (ParentRoleSource)
     * @param  list<string>|null  $granted  the permissions held (SchoolAccess passes the school's stored roles' grants);
     *                                      null means the permission registry's grants for $roles. A key no manifest
     *                                      declares is dropped.
     * @param  bool|null  $staff  whether any staff role, custom included, is held; null means any of $roles is a staff role
     */
    public function __construct(
        public string $userId,
        public array $roles,
        public ?string $staffId,
        public array $guardianIds,
        public ?string $studentId,
        PermissionRegistry $permissions,
        ?array $granted = null,
        ?bool $staff = null,
    ) {
        $declared = $permissions->permissions();
        $granted ??= array_keys(array_filter(
            $declared,
            fn (string $label, string $permission): bool => array_any($roles, fn (Role $role): bool => $permissions->allows($role, $permission)),
            ARRAY_FILTER_USE_BOTH,
        ));

        $set = [];
        foreach ($granted as $permission) {
            if (isset($declared[$permission])) {
                $set[$permission] = true;
            }
        }
        $this->granted = $set;
        $this->staff = $staff ?? array_any($roles, fn (Role $role): bool => $role->isStaff());
    }

    /** The access bound for this request (by the tenant middleware), or null outside a school. */
    public static function current(): ?self
    {
        $access = app()->bound(self::class) ? app(self::class) : null;

        return $access instanceof self ? $access : null;
    }

    public static function none(string $userId, PermissionRegistry $permissions): self
    {
        return new self($userId, [], null, [], null, $permissions);
    }

    /** A platform owner's access under a support grant: Support, and nothing else (SchoolAccess). */
    public static function support(string $userId, PermissionRegistry $permissions): self
    {
        return new self($userId, [Role::Support], null, [], null, $permissions);
    }

    /**
     * Whether the request's access belongs to the signed-in user and grants $permission: the check an Action makes
     * when it must refuse anyone else, a job or the console included (no access bound there).
     */
    public static function currentCan(string $permission): bool
    {
        $access = self::current();

        return $access !== null && $access->userId === Auth::id() && $access->can($permission);
    }

    /**
     * The request's own access when it grants $permission (currentCan), for the Action that then needs who it is;
     * AuthorizationException otherwise, a job or the console included.
     */
    public static function require(string $permission): self
    {
        return self::requireAny($permission);
    }

    /** require() for an Action that more than one permission allows: the request's own access when it grants any. */
    public static function requireAny(string ...$permissions): self
    {
        $access = self::requireUser();
        foreach ($permissions as $permission) {
            if ($access->can($permission)) {
                return $access;
            }
        }

        throw new AuthorizationException;
    }

    /**
     * The request's own access, the signed-in user's (currentCan's rule, with no permission asked): for an Action
     * that needs who acts; AuthorizationException for a job, the console, or an access bound for someone else.
     */
    public static function requireUser(): self
    {
        $access = self::current();
        if ($access === null || $access->userId !== Auth::id()) {
            throw new AuthorizationException;
        }

        return $access;
    }

    /** Whether the user holds anything here: a role, or a custom school role (which is not listed in $roles). */
    public function hasAnyRole(): bool
    {
        return $this->roles !== [] || $this->staff;
    }

    /** Whether this is a staff member's access (any staff role, custom included) or support's: what the staff web is for. */
    public function isStaff(): bool
    {
        return $this->staff || $this->has(Role::Support);
    }

    /** Support and nothing else: a platform owner under a support grant. What `via = support` and the request audit key off. */
    public function isSupportOnly(): bool
    {
        return $this->roles === [Role::Support];
    }

    public function has(Role $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    /** Whether the user's roles here grant the permission: a lookup in the set built once; it never queries. */
    public function can(string $permission): bool
    {
        return isset($this->granted[$permission]);
    }
}

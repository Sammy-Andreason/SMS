<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Authorization\Contracts\StaffRoleSource;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use LogicException;

/**
 * Works out what a user is in a school, from the school's own data only: the user's live bindings
 * (IdentityBinder::liveBindings, read under RLS with no bypass) and the records they bind. A binding whose
 * record no longer carries the proved contact, or is no longer login-eligible, counts for nothing. A platform
 * owner holds Support while the school has an active support grant, and nothing else, ever. Called
 * fresh on every request; nothing is cached.
 */
final readonly class SchoolAccess
{
    public function __construct(
        private CurrentSchool $current,
        private StaffRoleSource $staffRoles,
        private IdentityBinder $binder,
        private PermissionRegistry $permissions,
    ) {}

    /** $school must be the current school, so RLS shows only its rows. */
    public function resolve(User $user, School $school): AccessContext
    {
        if ($this->current->id() !== $school->id) {
            throw new LogicException('SchoolAccess::resolve must run with that school as the current school.');
        }

        if (! $school->is_active) {
            return AccessContext::none($user->id, $this->permissions);
        }

        // A platform owner's account is support-only (fix C1): it takes no role from a binding in any school, even a
        // staff record it made for itself as support, only Support, and only while the school has an active support
        // grant (ARCHITECTURE 2.4). So its access ends with the grant, and its only role is always Support, which is
        // what AuditSupportRequests and AuditWriter's via = support test for. Read under RLS in this school only, by
        // the application's clock, on every request.
        if ($user->is_platform_owner) {
            return SupportGrant::query()->active()->exists()
                ? new AccessContext($user->id, [Role::Support], null, [], null, $this->permissions)
                : AccessContext::none($user->id, $this->permissions);
        }

        $roles = [];
        $staffId = null;
        $guardianIds = [];
        $studentId = null;

        foreach ($this->binder->liveBindings($user) as $binding) {
            $subjectId = $binding['subject_id'];

            switch ($binding['kind']) {
                case SubjectKind::Staff:
                    $staffRoles = $this->staffRoles->rolesFor($subjectId);
                    if ($staffRoles !== []) {
                        $staffId ??= $subjectId;
                        array_push($roles, ...$staffRoles);
                    }
                    break;
                case SubjectKind::Guardian:
                    $guardianIds[] = $subjectId;
                    $roles[] = Role::Parent;
                    break;
                case SubjectKind::Student:
                    $studentId ??= $subjectId;
                    $roles[] = Role::Student;
                    break;
            }
        }

        return new AccessContext(
            $user->id,
            array_values(array_filter(Role::cases(), fn (Role $role): bool => in_array($role, $roles, true))),
            $staffId,
            $guardianIds,
            $studentId,
            $this->permissions,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Authorization\Contracts\ParentRoleSource;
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
 * record no longer carries the proved contact, or is no longer login-eligible, counts for nothing. A guardian
 * binding makes a parent only while the guardian has a current link to a student here (ParentRoleSource; a
 * guardian with none is like a staff member with no roles: the binding stays and gives nothing). A platform
 * owner holds Support while the school has an active support grant, and nothing else, ever. A staff
 * member's permissions are what the school's own roles grant (SchoolRoles::grantsOf, custom roles included); a parent's
 * and a student's, and support's, are the permission registry's. Called fresh on every request; nothing is cached.
 */
final readonly class SchoolAccess
{
    public function __construct(
        private CurrentSchool $current,
        private StaffRoleSource $staffRoles,
        private ParentRoleSource $parents,
        private IdentityBinder $binder,
        private PermissionRegistry $permissions,
        private SchoolRoles $schoolRoles,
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

        // Support-only, whatever records carry the owner's contact (even one made for itself as support), so its
        // access ends with the grant and every request it makes is audited as support.
        if ($user->is_platform_owner) {
            return SupportGrant::query()->active()->exists()
                ? AccessContext::support($user->id, $this->permissions)
                : AccessContext::none($user->id, $this->permissions);
        }

        $roles = [];
        $roleIds = [];
        $staffId = null;
        $guardianIds = [];
        $studentId = null;

        foreach ($this->binder->liveBindings($user) as $binding) {
            $subjectId = $binding['subject_id'];

            switch ($binding['kind']) {
                case SubjectKind::Staff:
                    $held = $this->staffRoles->roleIdsFor($subjectId);
                    if ($held !== []) {
                        $staffId ??= $subjectId;
                        array_push($roleIds, ...$held);
                    }
                    break;
                case SubjectKind::Guardian:
                    if ($this->parents->isParent($subjectId)) {
                        $guardianIds[] = $subjectId;
                        $roles[] = Role::Parent;
                    }
                    break;
                case SubjectKind::Student:
                    $studentId ??= $subjectId;
                    $roles[] = Role::Student;
                    break;
            }
        }

        // One lookup for every staff role held, built-in and custom alike: the school's stored grants decide.
        $grants = $this->schoolRoles->grantsOf(array_values(array_unique($roleIds)));
        $granted = $grants['permissions'];
        foreach ([Role::Parent, Role::Student] as $role) {
            if (in_array($role, $roles, true)) {
                array_push($granted, ...$this->permissions->map()[$role->value]);
            }
        }
        $roles = [...$grants['builtIns'], ...$roles];

        return new AccessContext(
            $user->id,
            array_values(array_filter(Role::cases(), fn (Role $role): bool => in_array($role, $roles, true))),
            $staffId,
            $guardianIds,
            $studentId,
            $this->permissions,
            array_values(array_unique($granted)),
            $roleIds !== [],
        );
    }
}

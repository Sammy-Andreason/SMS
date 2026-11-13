<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Authorization\Contracts\StaffRoleSource;
use App\Platform\Identity\Models\SchoolLogin;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Works out what a user is in a school, from the school's own data only: the user's school_logins rows, read
 * under RLS through the school scope (no bypass), and the records they bind. Called fresh on every request;
 * nothing is cached.
 */
final readonly class SchoolAccess
{
    public function __construct(
        private CurrentSchool $current,
        private StaffRoleSource $staffRoles,
        private PermissionRegistry $permissions,
    ) {}

    /** $school must be the current school, so RLS shows only its rows. */
    public function resolve(User $user, School $school): AccessContext
    {
        if ($this->current->id() !== $school->id) {
            throw new LogicException('SchoolAccess::resolve must run with that school as the current school.');
        }

        if (! $school->is_active) {
            return AccessContext::none($this->permissions);
        }

        $roles = [];
        $staffId = null;
        $guardianIds = [];
        $studentId = null;

        $logins = SchoolLogin::query()->where('user_id', $user->id)->orderBy('id')->get();

        foreach ($logins as $login) {
            $subjectId = $login->subjectId();

            switch ($login->subject_kind) {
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
                    if ($this->studentMaySignIn($subjectId)) {
                        $studentId ??= $subjectId;
                        $roles[] = Role::Student;
                    }
                    break;
            }
        }

        // Role::Support comes from an active support grant for a platform owner (Task 15); none exist yet.

        return new AccessContext(
            array_values(array_filter(Role::cases(), fn (Role $role): bool => in_array($role, $roles, true))),
            $staffId,
            $guardianIds,
            $studentId,
            $this->permissions,
        );
    }

    /** The same rule as the identity lookups: login_enabled and still active (not left). */
    private function studentMaySignIn(string $studentId): bool
    {
        return DB::table('students')
            ->where('id', $studentId)
            ->where('login_enabled', true)
            ->where('status', 'active')
            ->exists();
    }
}

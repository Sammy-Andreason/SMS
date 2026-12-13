<?php

declare(strict_types=1);

namespace App\Platform\Identity\Http;

use App\Platform\Authorization\Contracts\StaffRoleSource;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Identity\ContactDirectory;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolLogo;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /api/v1/me: who the signed-in user is, and what they are in each school they belong to. */
#[Group('Me')]
final class MeController
{
    /** The `roles` entry for anyone holding a staff role, built-in or the school's own. */
    public const string STAFF = 'staff';

    public function __construct(
        private readonly ContactDirectory $directory,
        private readonly CurrentSchool $current,
        private readonly SchoolAccess $access,
        private readonly StaffRoleSource $staffRoles,
        private readonly SchoolRoles $schoolRoles,
    ) {}

    /**
     * Who I am, and my schools.
     *
     * Each active school the user holds a role in, with the roles held there. `roles` holds the built-in role keys
     * and `staff` for anyone who is staff (a school's own role included); `role_names` the school's names of the
     * roles held, for display; `unread_count` the unread notices of the user's inbox there. A school where the user
     * holds nothing is left out, and so is support access.
     *
     * @response array{user: array{id: string, display_name: string}, schools: list<array{id: string, name: string, slug: string, logo_url: string|null, roles: list<'school_admin'|'principal'|'accountant'|'facilitator'|'librarian'|'parent'|'student'|'staff'>, role_names: list<string>, unread_count: int}>}
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        $schoolIds = array_values(array_unique(array_column($this->directory->schoolsFor($user), 'school_id')));
        $schools = [];

        foreach (School::query()->whereIn('id', $schoolIds)->orderBy('name')->orderBy('id')->get() as $school) {
            $entry = $this->current->run($school, fn (School $school): ?array => $this->entry($user, $school));
            if ($entry !== null) {
                $schools[] = $entry;
            }
        }

        return (new MeResource($user, $schools))->response($request);
    }

    /**
     * What $user is in $school (the current school), or null when nothing that the apps show.
     *
     * @return array{id: string, name: string, slug: string, logo_url: string|null, roles: list<string>, role_names: list<string>, unread_count: int}|null
     */
    private function entry(User $user, School $school): ?array
    {
        $access = $this->access->resolve($user, $school);
        if (! $access->hasAnyRole() || $access->isSupportOnly()) {
            return null;
        }

        $held = array_values(array_filter($access->roles, fn (Role $role): bool => $role !== Role::Support));
        $roles = array_map(fn (Role $role): string => $role->value, $held);
        $names = $access->staffId === null ? [] : $this->schoolRoles->namesOf($this->staffRoles->roleIdsFor($access->staffId));

        if ($access->isStaff()) {
            $roles[] = self::STAFF;
        }
        foreach ([Role::Parent, Role::Student] as $role) {
            if ($access->has($role)) {
                $names[] = __('role.'.$role->value);
            }
        }

        return [
            'id' => $school->id,
            'name' => $school->name,
            'slug' => $school->slug,
            'logo_url' => SchoolLogo::url($school),
            'roles' => $roles,
            'role_names' => $names,
            // The same rows the inbox API counts (InboxController::unreadCount), for this access.
            'unread_count' => InboxNotification::query()->addressedTo($access)->whereNull('read_at')->count(),
        ];
    }
}

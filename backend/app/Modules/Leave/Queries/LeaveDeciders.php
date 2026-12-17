<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LeavePermission;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Identity\BoundUsers;
use App\Platform\Identity\SubjectKind;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who decides staff leave in the current school (plan L4, L5): every staff member not archived who holds one of the
 * school's roles, a custom one included, that holds leave.request.decide (a granted row of school_role_permissions;
 * a row the school set to false took it away).
 */
final readonly class LeaveDeciders
{
    public function __construct(private BoundUsers $bound) {}

    /** @return list<string> their staff ids, in id order */
    public function staffIds(): array
    {
        $roles = SchoolRolePermission::query()
            ->where('permission', LeavePermission::REQUEST_DECIDE)
            ->where('granted', true)
            ->select('role_id');

        /** @var list<string> $ids */
        $ids = Staff::query()->active()
            ->whereHas('roles', fn (Builder $role): Builder => $role->whereIn('role_id', $roles))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        return $ids;
    }

    /**
     * Those of them who can sign in to this school (a login bound to their staff record), in id order: the ones who
     * can open a request and decide it. A request nobody else of these could decide is refused (D29, review M7).
     *
     * @return list<string>
     */
    public function whoCanSignIn(): array
    {
        return array_values(array_filter($this->staffIds(), fn (string $id): bool => $this->bound->has(SubjectKind::Staff, $id)));
    }
}

<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Actions;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Contracts\RoleHolders;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a custom school role nobody holds, with its permission rows. Needs school.roles.manage. A built-in role is
 * never deleted; nor is a role any staff record holds, archived ones included (ruling R9). Each row is deleted through
 * its model, so each is audited; the role's own `deleted` event is the record of the delete.
 *
 * The role's row is locked first: a staff save giving it at the same moment holds that row (its staff_roles insert
 * checks the foreign key), so whichever comes second waits and then sees what the other did. Should a staff_roles row
 * still arrive, the foreign key refuses the delete and it is answered the same way.
 */
final readonly class DeleteSchoolRole
{
    public function __construct(private RoleHolders $holders) {}

    public function handle(SchoolRole $role): void
    {
        AccessContext::require(PermissionRegistry::ROLES_MANAGE);

        try {
            DB::transaction(function () use ($role): void {
                $stored = SchoolRole::query()->whereKey($role->getKey())->lockForUpdate()->first()
                    ?? throw new FieldError('role', 'settings.roles.gone');

                if ($stored->isBuiltIn()) {
                    throw new FieldError('role', 'settings.roles.delete_built_in');
                }

                if ($this->holders->isHeld($stored->id)) {
                    throw new FieldError('role', 'settings.roles.delete_held');
                }

                foreach ($stored->permissions()->get() as $row) {
                    $row->delete();
                }
                $stored->delete();
            });
        } catch (QueryException $e) {
            if (Violation::is($e, 'staff_roles_school_id_role_id_foreign')) {
                throw new FieldError('role', 'settings.roles.delete_held');
            }

            throw $e;
        }

        $role->exists = false;
    }
}

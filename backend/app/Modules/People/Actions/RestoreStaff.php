<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Models\Staff;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * Brings an archived staff member of the current school back (owner decision O17): `archived_at` is cleared and
 * Auditable writes `people.staff.restored`, with the reason when one is given. Their login is bound again in the
 * same transaction through the model's own reconciliation (ReconcilesLogins: the record is login-eligible again,
 * so a contact its owner has proved binds as it does on any save), so their roles here answer on their next
 * request. A staff member who is not archived is left as they are, and nothing is written. Nobody restores a staff
 * member stronger than they are (WithinOwnRoles).
 */
final readonly class RestoreStaff
{
    public function __construct(
        private CurrentSchool $current,
        private WithinOwnRoles $withinOwnRoles,
    ) {}

    public function handle(Staff $staff, ?string $reason = null): Staff
    {
        $this->current->require();

        return DB::transaction(function () use ($staff, $reason): Staff {
            WithinOwnRoles::lock($staff);
            $this->withinOwnRoles->assertMayArchiveOrRestore($staff);

            $staff->archived_at = null;
            $staff->withAuditReason($reason)->save();

            return $staff;
        });
    }
}

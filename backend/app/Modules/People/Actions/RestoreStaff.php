<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Events\StaffRestored;
use App\Modules\People\Models\Staff;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Brings an archived staff member of the current school back (owner decision O17): `archived_at` is cleared and
 * Auditable writes `people.staff.restored`, with the reason when one is given. Their login is bound again in the
 * same transaction through the model's own reconciliation (ReconcilesLogins: the record is login-eligible again,
 * so a contact its owner has proved binds as it does on any save), so their roles here answer on their next
 * request. A staff member who is not archived is left as they are, and nothing is written. Nobody restores a staff
 * member stronger than they are (WithinOwnRoles). Once saved, StaffRestored is dispatched in the same transaction, with
 * when they had been archived (Leave lapses what was left after a year or more away, D30).
 */
final readonly class RestoreStaff
{
    public function __construct(
        private CurrentSchool $current,
        private WithinOwnRoles $withinOwnRoles,
    ) {}

    public function handle(Staff $staff, ?string $reason = null): Staff
    {
        // Said first for the reader; without it the staff row's school scope refuses the same way (MissingSchoolContext),
        // so that mutant is ignored.
        $this->current->require(); // @pest-mutate-ignore: RemoveMethodCall

        return DB::transaction(function () use ($staff, $reason): Staff {
            WithinOwnRoles::lock($staff);
            $this->withinOwnRoles->assertMayArchiveOrRestore($staff);

            // As the locked row has it, not the caller's copy: a second restore of a stale model tells nobody (review M1).
            $archivedAt = $staff->refresh()->archived_at;
            $staff->archived_at = null;
            $staff->withAuditReason($reason)->save();

            if ($archivedAt !== null) {
                StaffRestored::dispatch($staff->id, CarbonImmutable::instance($archivedAt));
            }

            return $staff;
        });
    }
}

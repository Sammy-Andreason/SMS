<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\EverySchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Each school runs in its own CurrentSchool::run and transaction, which a migration transaction would refuse. */
    public $withinTransaction = false;

    /**
     * The staff already there, in every school (active or not): those who hold the built-in facilitator role do not
     * work during student breaks; everyone else keeps the column's yes (design 2026-12-18, the default the owner was
     * recommended). Archived staff too, so a restored facilitator comes back as the others are. Through the model, so
     * each change is audited as people.staff.updated, with its reason. The history of the switch starts in 000005.
     * Idempotent: only rows still at yes are touched.
     */
    public function up(): void
    {
        EverySchool::each(function (): void {
            $facilitators = Staff::query()
                ->where('works_during_breaks', true)
                ->whereHas('roles', fn (Builder $role) => $role->whereHas('schoolRole', fn (Builder $schoolRole) => $schoolRole->where('built_in', Role::Facilitator)))
                ->orderBy('id')
                ->get();

            foreach ($facilitators as $staff) {
                $staff->works_during_breaks = false;
                $staff->withAuditReason('Default set from roles (staff working calendar)')->save();
            }
        });
    }

    public function down(): void
    {
        // Nothing: 000002's down drops the column.
    }
};

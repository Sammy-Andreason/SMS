<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBreakSwitch;
use App\Platform\Tenancy\EverySchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Each school runs in its own CurrentSchool::run and transaction, which a migration transaction would refuse. */
    public $withinTransaction = false;

    /**
     * The first history row of every staff member already there, in every school (active or not, archived staff too):
     * the switch as 000003 left it, in force from the school's today. Before that day everyone follows the school
     * days, as they did, so no weekday of a past month turns into "not marked" (review I1). Idempotent: only staff
     * with no row yet get one.
     */
    public function up(): void
    {
        EverySchool::each(function (): void {
            $today = app(SchoolClock::class)->today()->toDateString();

            foreach (Staff::query()->whereDoesntHave('breakSwitches')->orderBy('id')->get(['id', 'works_during_breaks']) as $staff) {
                StaffBreakSwitch::query()->create(['staff_id' => $staff->id, 'works_during_breaks' => $staff->works_during_breaks, 'effective_from' => $today]);
            }
        });
    }

    public function down(): void
    {
        // Nothing: 000004's down drops the table.
    }
};

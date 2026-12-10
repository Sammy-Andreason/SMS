<?php

declare(strict_types=1);

use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Tenancy\EverySchool;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Each school runs in its own CurrentSchool::run and transaction, which a migration transaction would refuse. */
    public $withinTransaction = false;

    /**
     * Every existing staff role row, in every school (active or not), points at the school's built-in role of the same
     * key. Through the model, so each change is audited as people.staff_role.updated. Idempotent: only rows with no
     * role_id are touched, so a rerun after a failure finishes the job.
     */
    public function up(): void
    {
        EverySchool::each(function (): void {
            $roles = app(SchoolRoles::class);

            foreach (StaffRole::query()->whereNull('role_id')->orderBy('id')->get() as $row) {
                $row->role_id = $roles->builtIn($row->role ?? throw new LogicException("Staff role [{$row->id}] has neither role nor role_id."))->id;
                $row->save();
            }
        });
    }

    public function down(): void
    {
        // Nothing: 000003's down drops the column.
    }
};

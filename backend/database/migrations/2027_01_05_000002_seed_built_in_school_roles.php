<?php

declare(strict_types=1);

use App\Platform\Authorization\BuiltInRoles;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Each school is seeded in its own CurrentSchool::run and transaction, which a migration transaction would refuse. */
    public $withinTransaction = false;

    /**
     * Every existing school, active or not, gets the five built-in roles with today's registry grants (BuiltInRoles).
     * Idempotent: a school that has them is left alone, so a rerun after a failure finishes the job.
     */
    public function up(): void
    {
        app(BuiltInRoles::class)->seedEverySchool();
    }

    public function down(): void
    {
        // Nothing: the roles table's own migration drops them.
    }
};

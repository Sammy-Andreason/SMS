<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A leave year opened for one staff member and one leave type (plan L2, T19 to T21; Fact, insert-only): the policy
     * version it used, the days granted and the days carried in from the year before. Once per staff member, type and
     * year (the unique key), so a second run of the opening changes nothing. Written by OpenLeaveYear only; its ledger
     * lines point at it.
     */
    public function up(): void
    {
        Schema::create('leave_year_openings', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantForeign('leave_type_id', 'leave_types');
            $table->smallInteger('leave_year');
            $table->tenantForeign('policy_version_id', 'leave_policy_versions');
            $table->decimal('granted_days', 5, 1);
            $table->decimal('carried_days', 5, 1);
            $table->timestampTz('opened_at');

            $table->unique(['school_id', 'staff_id', 'leave_type_id', 'leave_year'], 'leave_year_openings_once_unique');
            // Whether a type's year was opened for anyone (LeavePolicies::isOpened, T113).
            $table->index(['school_id', 'leave_type_id', 'leave_year']);
            $table->checkConstraint('days', 'granted_days >= 0 and mod(granted_days * 2, 1) = 0 and carried_days >= 0 and mod(carried_days * 2, 1) = 0');

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_year_openings');
    }
};

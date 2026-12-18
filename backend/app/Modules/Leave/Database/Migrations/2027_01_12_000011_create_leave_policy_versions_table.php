<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A leave type's yearly policy from a leave year on (T14): its days a year, and whether unused days carry forward,
     * up to a cap. The version in force for a year is the latest at or before it (LeavePolicies). Changed freely until
     * a year opening uses it (`used_at`, set once by L2), then frozen.
     */
    public function up(): void
    {
        Schema::create('leave_policy_versions', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('leave_type_id', 'leave_types');
            $table->smallInteger('effective_year');
            $table->decimal('yearly_days', 5, 1);
            $table->boolean('carries_forward');
            $table->decimal('carry_forward_cap', 5, 1)->nullable();
            $table->timestampTz('used_at')->nullable();

            $table->unique(['school_id', 'leave_type_id', 'effective_year']);
            $table->checkConstraint('days', 'yearly_days >= 0 and yearly_days <= 366 and mod(yearly_days * 2, 1) = 0');
            $table->checkConstraint('cap', 'carry_forward_cap is null or (carry_forward_cap >= 0 and carry_forward_cap <= 366 and mod(carry_forward_cap * 2, 1) = 0)');
            $table->checkConstraint('cap_needs_carry', 'carry_forward_cap is null or carries_forward');
            $table->freezeRows(settableOnce: ['used_at'], when: 'old.used_at is not null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_policy_versions');
    }
};

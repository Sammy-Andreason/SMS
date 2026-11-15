<?php

declare(strict_types=1);

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Queries\Schema\ScheduleTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A plan's discount in a schedule version (design 3.3, D2; Config): a rate from 0 up to (not including) 1, as
     * numeric(9,6), which only ever multiplies a Money (InstalmentAmount). One per version and plan. Unchanged once
     * the version is published (fee_schedule_plan_terms_published).
     */
    public function up(): void
    {
        Schema::create('fee_schedule_plan_terms', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_schedule_version_id', 'fee_schedule_versions');
            $table->enum_check('plan', FeePlan::class);
            $table->decimal('discount_rate', 9, 6)->default(0);

            $table->unique(['school_id', 'fee_schedule_version_id', 'plan']);
            $table->checkConstraint('discount_rate_range', 'discount_rate >= 0 and discount_rate < 1');
        });

        ScheduleTriggers::createDraftOnlyCheck('fee_schedule_plan_terms');
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_schedule_plan_terms');
    }
};

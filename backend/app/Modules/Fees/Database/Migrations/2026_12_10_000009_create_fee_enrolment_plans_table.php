<?php

declare(strict_types=1);

use App\Modules\Fees\FeePlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A fee enrolment's plan from a month (design 3.5; Config): the plan in force for month M is the row with the
     * greatest effective_from on or before M. One row per fee enrolment and month. Written by EnsureFeeEnrolment
     * (the default, D5), SetFeePlan and SetPlanForMany (D6).
     */
    public function up(): void
    {
        Schema::create('fee_enrolment_plans', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_enrolment_id', 'fee_enrolments');
            $table->enum_check('plan', FeePlan::class);
            $table->date('effective_from');

            $table->unique(['school_id', 'fee_enrolment_id', 'effective_from']);
            $table->checkConstraint('effective_first_of_month', 'extract(day from effective_from) = 1');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_enrolment_plans');
    }
};

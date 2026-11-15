<?php

declare(strict_types=1);

use App\Modules\Fees\FeePlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The fee calendar (design 3.3; Config): per academic year and plan, its instalments in order (seq), each the
     * whole months it covers, the day it is issued and the day it is due. The rows of one year and plan never
     * overlap. Written by CreateFeeCalendar and RecreateFeeCalendar, a row's dates moved by SaveInstalment; C5b
     * freezes a row once a charge points at it.
     */
    public function up(): void
    {
        Schema::create('fee_plan_instalments', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('academic_year_id', 'academic_years');
            $table->enum_check('plan', FeePlan::class);
            $table->integer('seq');
            $table->date('covers_from');
            $table->date('covers_to');
            $table->date('issue_on');
            $table->date('due_on');

            $table->unique(['school_id', 'academic_year_id', 'plan', 'seq']);
            $table->noOverlappingDates('covers_from', 'covers_to', ['academic_year_id', 'plan']);
            $table->checkConstraint('seq_positive', 'seq >= 1');
            $table->checkConstraint('covers_from_first_of_month', 'extract(day from covers_from) = 1');
            $table->checkConstraint('covers_to_last_of_month', 'extract(day from covers_to + 1) = 1');
            $table->checkConstraint('covers_in_order', 'covers_from <= covers_to');
            $table->checkConstraint('issue_not_after_due', 'issue_on <= due_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_plan_instalments');
    }
};

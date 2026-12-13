<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each enrolment's morning marks of one month, counted (Draft: a projection rebuilt from the marks at any time,
     * S200). Only the marks: the calendar and the placements are applied when a report reads it.
     */
    public function up(): void
    {
        Schema::create('attendance_monthly_summaries', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('enrolment_id', 'enrolments');
            $table->date('month');
            $table->integer('days_present');
            $table->integer('days_absent');
            $table->integer('days_leave');
            $table->integer('days_left_early');

            $table->unique(['school_id', 'enrolment_id', 'month'], 'attendance_monthly_summaries_month_unique');
            $table->checkConstraint('month_first_day_check', 'extract(day from month) = 1');
            $table->checkConstraint('days_check', 'days_present >= 0 and days_absent >= 0 and days_leave >= 0 and days_left_early >= 0');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_monthly_summaries');
    }
};

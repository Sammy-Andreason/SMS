<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The family was told of a student's absence on a day (S29; Fact): one row per student and day makes a second
     * alert impossible. corrected_at is set once, when they are told the student was present after all.
     */
    public function up(): void
    {
        Schema::create('attendance_absence_alerts', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('enrolment_id', 'enrolments');
            $table->date('attendance_date');
            $table->timestampTz('sent_at');
            $table->timestampTz('corrected_at')->nullable();

            $table->unique(['school_id', 'enrolment_id', 'attendance_date'], 'attendance_absence_alerts_day_unique');
            $table->freezeRows(settableOnce: ['corrected_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_absence_alerts');
    }
};

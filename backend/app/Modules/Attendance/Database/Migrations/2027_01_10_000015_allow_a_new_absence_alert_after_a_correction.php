<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One open absence alert per student and day, not one alert (S188): once the family was told the student was
     * present after all (corrected_at set), a new absence that day is a new alert, so their last message matches the
     * mark. An absence marked again while the alert is open still sends nothing.
     */
    public function up(): void
    {
        Schema::table('attendance_absence_alerts', function (Blueprint $table) {
            $table->dropUnique('attendance_absence_alerts_day_unique');
            $table->uniqueWhere('attendance_absence_alerts_open_unique', ['school_id', 'enrolment_id', 'attendance_date'], 'corrected_at is null');
            $table->index(['school_id', 'enrolment_id', 'attendance_date'], 'attendance_absence_alerts_day_index');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_absence_alerts', function (Blueprint $table) {
            $table->dropIndex('attendance_absence_alerts_day_index');
            $table->dropIndex('attendance_absence_alerts_open_unique');
            $table->unique(['school_id', 'enrolment_id', 'attendance_date'], 'attendance_absence_alerts_day_unique');
        });
    }
};

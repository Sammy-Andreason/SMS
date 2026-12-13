<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The conflict rule compares mark events' times to the microsecond (ARCH 6.2), so the event log keeps them so:
     * rounded to the second, two marks of one student a moment apart would tie, and an event weighed as it arrived
     * could weigh otherwise when read back (a replay, a held event decided later). AttendanceMarkEvent writes every
     * time with microseconds (its dateFormat). Widening only: no value changes.
     */
    public function up(): void
    {
        Schema::table('attendance_mark_events', function (Blueprint $table) {
            foreach (['recorded_at_device', 'device_sent_at', 'received_at', 'effective_recorded_at'] as $column) {
                $table->timestampTz($column, 6)->change();
            }
            foreach (['reviewed_at', 'created_at', 'updated_at'] as $column) {
                $table->timestampTz($column, 6)->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance_mark_events', function (Blueprint $table) {
            foreach (['recorded_at_device', 'device_sent_at', 'received_at', 'effective_recorded_at'] as $column) {
                $table->timestampTz($column)->change();
            }
            foreach (['reviewed_at', 'created_at', 'updated_at'] as $column) {
                $table->timestampTz($column)->nullable()->change();
            }
        });
    }
};

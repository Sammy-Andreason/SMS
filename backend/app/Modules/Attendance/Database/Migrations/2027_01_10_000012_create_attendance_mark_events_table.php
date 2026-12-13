<?php

declare(strict_types=1);

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Queries\Schema\HeldEventsIndex;
use App\Modules\Attendance\ReviewDecision;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every mark a phone sent (ARCHITECTURE 6.1 and 6.2; Fact, S21): the change log. The id is the phone's. Kept as
     * received, with its arrival outcome; a winner points at the event it replaced, a loser at the one that beat it
     * (S55), neither by foreign key, and nothing points into this table (ARCH 9.3). Only the three review columns are
     * ever set, once each, when the office decides a held event (S53).
     */
    public function up(): void
    {
        Schema::create('attendance_mark_events', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('session_id', 'attendance_sessions');
            $table->tenantForeign('enrolment_id', 'enrolments');
            $table->enum_check('status', MarkStatus::class);
            $table->smallInteger('left_at_period')->nullable();
            $table->tenantForeign('recorded_by_staff_id', 'staff');
            $table->uuid('device_id');
            $table->timestampTz('recorded_at_device');
            $table->timestampTz('device_sent_at');
            $table->timestampTz('received_at');
            $table->timestampTz('effective_recorded_at');
            $table->enum_check('outcome', EventOutcome::class);
            $table->uuid('superseded_by_event_id')->nullable();
            $table->uuid('replaced_event_id')->nullable();
            $table->enum_check('review_decision', ReviewDecision::class)->nullable();
            $table->foreignUuid('reviewed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('reviewed_at')->nullable();

            $table->index(['school_id', 'session_id', 'enrolment_id']);
            // The FK to the global users table needs its own index; it cannot lead with school_id.
            $table->index('reviewed_by_user_id');
            $table->checkConstraint('left_at_period_check', "(status = 'left_early') = (left_at_period is not null) and (left_at_period is null or left_at_period between 1 and 12)");
            $table->checkConstraint('review_check', "(review_decision is null) = (reviewed_at is null) and (review_decision is null) = (reviewed_by_user_id is null) and (review_decision is null or outcome = 'held_for_review')");
            $table->freezeRows(settableOnce: ['review_decision', 'reviewed_by_user_id', 'reviewed_at']);
        });

        HeldEventsIndex::create();
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_mark_events');
    }
};

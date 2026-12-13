<?php

declare(strict_types=1);

use App\Modules\Attendance\MarkStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The current mark of one student in one session (ARCHITECTURE 6.1; Fact, S22). Only its state moves (status,
     * the period left at, the winning event and the change number), and only through Sync\ApplyMark (S52); nothing is
     * deleted. winning_event_id points into the event log without a foreign key (ARCH 9.3); null for a session's
     * default mark, which any event beats (S20). change_seq is the sync counter's value at the last change (6.3).
     */
    public function up(): void
    {
        Schema::create('attendance_marks', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('session_id', 'attendance_sessions');
            $table->tenantForeign('enrolment_id', 'enrolments');
            $table->enum_check('status', MarkStatus::class);
            $table->smallInteger('left_at_period')->nullable();
            $table->uuid('winning_event_id')->nullable();
            $table->bigInteger('change_seq');

            $table->unique(['school_id', 'session_id', 'enrolment_id'], 'attendance_marks_session_enrolment_unique');
            $table->index(['school_id', 'change_seq']);
            $table->checkConstraint('left_at_period_check', "(status = 'left_early') = (left_at_period is not null) and (left_at_period is null or left_at_period between 1 and 12)");
            $table->freezeRows(changeable: ['status', 'left_at_period', 'winning_event_id', 'change_seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_marks');
    }
};

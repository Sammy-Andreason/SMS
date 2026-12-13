<?php

declare(strict_types=1);

use App\Modules\Attendance\LeaveReason;
use App\Modules\Attendance\LeaveStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Leave a parent asks for a child (S34; Master). The first and last day are school days (trimmed at asking) and
     * school_days counts the school days between them at asking. The section is the one the child was placed in on
     * the first day, whose roll-call taker answers. Answered columns are set exactly when accepted or declined; a
     * cancel leaves them empty (the audit log says who cancelled).
     */
    public function up(): void
    {
        Schema::create('child_leave_requests', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->tenantForeign('section_id', 'sections');
            $table->tenantForeign('asked_by_guardian_id', 'guardians');
            $table->date('first_day');
            $table->date('last_day');
            $table->integer('school_days');
            $table->enum_check('reason', LeaveReason::class);
            $table->text('note')->nullable();
            $table->enum_check('status', LeaveStatus::class);
            $table->tenantForeign('answered_by_staff_id', 'staff', nullable: true);
            $table->timestampTz('answered_at')->nullable();
            $table->text('answer_note')->nullable();

            $table->index(['school_id', 'student_id', 'first_day']);
            $table->index(['school_id', 'section_id', 'status']);
            $table->checkConstraint('days_check', 'last_day >= first_day and school_days >= 1');
            $table->checkConstraint('answered_check', "(status in ('accepted', 'declined')) = (answered_by_staff_id is not null and answered_at is not null)");
            $table->checkConstraint('answer_note_check', "answer_note is null or status in ('accepted', 'declined')");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('child_leave_requests');
    }
};

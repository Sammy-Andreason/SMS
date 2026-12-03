<?php

declare(strict_types=1);

use App\Modules\Fees\ReminderOutcome;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One student's overdue reminder on one day (design 9.2, D30; Fact, insert-only): the step it took, what was
     * overdue and since when (the oldest overdue charge's due day, which the steps count from), the guardian it went
     * to (none when none has a phone), how it came out, and its notification delivery (a plain uuid: the delivery log
     * is a log table, which nothing references by foreign key). One a student a day (the unique key): a second run
     * that day, or two at once, finds it and sends nothing (SendFeeReminders).
     */
    public function up(): void
    {
        Schema::create('fee_reminders', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->tenantForeign('guardian_id', 'guardians', nullable: true);
            $table->date('reminder_date');
            $table->integer('step');
            $table->money('overdue_amount', positive: true);
            $table->date('oldest_due_on');
            $table->enum_check('outcome', ReminderOutcome::class);
            $table->uuid('delivery_id')->nullable();

            $table->unique(['school_id', 'student_id', 'reminder_date']);
            $table->index(['school_id', 'reminder_date']);
            $table->checkConstraint('step_from_one', 'step >= 1');
            // A send or the cap has its delivery; no phone, or a failure before the send, has none.
            $table->checkConstraint('delivery_as_outcome', "(delivery_id is not null) = (outcome in ('sent', 'skipped_cap'))");
            $table->checkConstraint('guardian_as_outcome', "(guardian_id is null) = (outcome = 'skipped_no_phone')");

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_reminders');
    }
};

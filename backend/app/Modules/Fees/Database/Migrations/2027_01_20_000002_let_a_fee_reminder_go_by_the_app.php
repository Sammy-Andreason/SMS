<?php

declare(strict_types=1);

use App\Modules\Fees\ReminderOutcome;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An overdue reminder may go by the app (Stage 2 part 3, F7; P24, P25): inbox, push and email, as the school's
     * `fees.reminders.channel` says.
     *  - the outcome CHECK is rebuilt from the enum as it is now: `notified` (told by the app) and
     *    `skipped_no_parent` (the student has no current guardian);
     *  - `guardian_as_outcome`: a reminder names its guardian unless no one could be reminded (no phone by SMS, no
     *    guardian by the app);
     *  - `delivery_as_outcome` is unchanged: a notified reminder has no delivery (notify() returns none; its inbox
     *    row, pushes and email are the Notifier's own records).
     */
    public function up(): void
    {
        Schema::table('fee_reminders', function (Blueprint $table) {
            $table->replaceEnumCheck('outcome', ReminderOutcome::class);
            $table->dropCheckConstraint('guardian_as_outcome');
            $table->checkConstraint('guardian_as_outcome', "(guardian_id is null) = (outcome in ('skipped_no_phone', 'skipped_no_parent'))");
        });
    }

    /**
     * Only while no reminder went by the app: the old rule cannot hold one. The outcome CHECK keeps the new cases,
     * which the enum still has (it is built from the enum).
     */
    public function down(): void
    {
        Schema::table('fee_reminders', function (Blueprint $table) {
            $table->dropCheckConstraint('guardian_as_outcome');
            $table->checkConstraint('guardian_as_outcome', "(guardian_id is null) = (outcome = 'skipped_no_phone')");
        });
    }
};

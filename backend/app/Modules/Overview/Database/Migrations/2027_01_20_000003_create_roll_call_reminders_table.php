<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A section's roll-call taker reminded by the principal on a day (G1, P29; Fact, insert-only): one row per section
     * and day, so a second tap reminds no one twice. The principal's today shows when each was reminded.
     */
    public function up(): void
    {
        Schema::create('roll_call_reminders', function (Blueprint $table) {
            $table->tenant();
            $table->date('reminder_date');
            $table->tenantForeign('section_id', 'sections');
            $table->tenantForeign('taker_staff_id', 'staff');
            $table->foreignUuid('reminded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('reminded_at');
            // The FK to the global users table needs its own index; it cannot lead with school_id.
            $table->index('reminded_by_user_id');

            $table->unique(['school_id', 'reminder_date', 'section_id'], 'roll_call_reminders_once_a_day');
        });

        Schema::table('roll_call_reminders', function (Blueprint $table) {
            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roll_call_reminders');
    }
};

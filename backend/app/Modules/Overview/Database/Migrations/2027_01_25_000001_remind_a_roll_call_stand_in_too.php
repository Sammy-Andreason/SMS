<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One roll-call reminder per section, day and taker, not per section and day (owner decision D51, Phase G review
     * M3): when the taker reminded goes on leave that day, whoever stands in becomes the taker and may be reminded too.
     * Each taker is still reminded once a day for a section.
     */
    public function up(): void
    {
        Schema::table('roll_call_reminders', function (Blueprint $table) {
            $table->dropUnique('roll_call_reminders_once_a_day');
            $table->unique(['school_id', 'reminder_date', 'section_id', 'taker_staff_id'], 'roll_call_reminders_once_a_day_per_taker');
        });
    }

    public function down(): void
    {
        Schema::table('roll_call_reminders', function (Blueprint $table) {
            $table->dropUnique('roll_call_reminders_once_a_day_per_taker');
            $table->unique(['school_id', 'reminder_date', 'section_id'], 'roll_call_reminders_once_a_day');
        });
    }
};

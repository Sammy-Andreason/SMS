<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A month whose attendance the school has finalised (B7; Fact, insert-only): one row per month, never reopened in
     * part 1 (S30). A mark event for a day in a finalised month is held for review (ARCH 6.2).
     */
    public function up(): void
    {
        Schema::create('attendance_month_finalisations', function (Blueprint $table) {
            $table->tenant();
            $table->date('month');
            $table->foreignUuid('finalised_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('finalised_at');
            // The FK to the global users table needs its own index; it cannot lead with school_id.
            $table->index('finalised_by_user_id');

            $table->unique(['school_id', 'month'], 'attendance_month_finalisations_month_unique');
            $table->checkConstraint('month_first_day_check', 'extract(day from month) = 1');
        });

        Schema::table('attendance_month_finalisations', function (Blueprint $table) {
            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_month_finalisations');
    }
};

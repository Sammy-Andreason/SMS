<?php

declare(strict_types=1);

use App\Modules\Fees\ScheduleStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The fee schedule's versions (design 3.3; Config): the prices of one academic year from an effective month. A
     * draft carries a provisional month (its year's first) until PublishSchedule sets the real one, its status, and
     * who published it, in one update; then the row never changes (fee_schedule_versions_freeze), and its lines and
     * plan terms neither (ScheduleTriggers). One published version per year and month; one draft per year.
     */
    public function up(): void
    {
        Schema::create('fee_schedule_versions', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('academic_year_id', 'academic_years');
            $table->date('effective_from');
            $table->enum_check('status', ScheduleStatus::class);
            $table->timestampTz('published_at')->nullable();
            $table->foreignUuid('published_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('published_by_user_id');

            $table->uniqueWhere('fee_schedule_versions_published_month_unique', ['school_id', 'academic_year_id', 'effective_from'], "status = 'published'");
            $table->uniqueWhere('fee_schedule_versions_one_draft_unique', ['school_id', 'academic_year_id'], "status = 'draft'");
            $table->checkConstraint('effective_first_of_month', 'extract(day from effective_from) = 1');
            $table->checkConstraint('published_complete', "(status = 'published') = (published_at is not null) and (status = 'published') = (published_by_user_id is not null)");
        });

        Schema::table('fee_schedule_versions', function (Blueprint $table) {
            $table->freezeRows(when: "old.status = 'published'");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_schedule_versions');
    }
};

<?php

declare(strict_types=1);

use App\Modules\Attendance\SessionKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One attendance taking (ARCHITECTURE 6.1; Master): a section's morning roll call of a day, or one period's. The
     * natural key is (section, day, kind, period), a null period equal to another (nulls not distinct, N9 and S31),
     * so two phones offline both making the morning session meet one row. Its id may be the phone's.
     */
    public function up(): void
    {
        Schema::create('attendance_sessions', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('academic_year_id', 'academic_years');
            $table->tenantForeign('section_id', 'sections');
            $table->date('attendance_date');
            $table->enum_check('kind', SessionKind::class);
            $table->smallInteger('period_no')->nullable();
            $table->tenantForeign('subject_id', 'subjects', nullable: true);
            $table->tenantForeign('taken_by_staff_id', 'staff');
            $table->integer('roster_count');
            $table->integer('present_count');
            $table->timestampTz('completed_at');

            $table->unique(['school_id', 'section_id', 'attendance_date', 'kind', 'period_no'], 'attendance_sessions_natural_key')->nullsNotDistinct();
            $table->index(['school_id', 'attendance_date']);
            $table->checkConstraint('period_no_kind_check', "(kind = 'morning') = (period_no is null)");
            $table->checkConstraint('period_no_range_check', 'period_no between 1 and 12');
            $table->checkConstraint('counts_check', 'roster_count >= 0 and present_count >= 0 and present_count <= roster_count');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_sessions');
    }
};

<?php

declare(strict_types=1);

use App\Modules\People\EnrolmentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An enrolment made by mistake is voided, never deleted (owner decision O12, ARCHITECTURE 3.4):
     *  - status takes 'void' (the CHECK is rebuilt from the enum as it is now);
     *  - one enrolment per student per year counts only the enrolments that are not void, so the student can be
     *    enrolled again that year;
     *  - a void enrolment keeps whatever leaving date it had, or none; for every other status, active still means
     *    exactly no leaving date.
     * The identity and placement triggers of 2026_11_18_000002 are untouched and hold for void rows too.
     */
    public function up(): void
    {
        Schema::table('enrolments', function (Blueprint $table) {
            $table->replaceEnumCheck('status', EnrolmentStatus::class);
            $table->dropUnique(['school_id', 'student_id', 'academic_year_id']);
            $table->uniqueWhere('enrolments_one_per_student_year', ['school_id', 'student_id', 'academic_year_id'], "status <> 'void'");
            $table->dropCheckConstraint('status_left_on_check');
            $table->checkConstraint('status_left_on_check', "status = 'void' or (status = 'active') = (left_on is null)");
        });
    }

    /**
     * Only while no enrolment is void: the old rules cannot hold a void row. The status CHECK keeps 'void', which
     * the enum still has (it is built from the enum).
     */
    public function down(): void
    {
        Schema::table('enrolments', function (Blueprint $table) {
            $table->dropCheckConstraint('status_left_on_check');
            $table->checkConstraint('status_left_on_check', "(status = 'active') = (left_on is null)");
            $table->dropIndex('enrolments_one_per_student_year');
            $table->unique(['school_id', 'student_id', 'academic_year_id']);
        });
    }
};

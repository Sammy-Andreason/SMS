<?php

declare(strict_types=1);

use App\Modules\People\EnrolmentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One enrolment per student per academic year, in one class (ARCHITECTURE 3.6). Fees, attendance and results
     * point at it; section changes are placements under it.
     */
    public function up(): void
    {
        Schema::create('enrolments', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->tenantForeign('academic_year_id', 'academic_years');
            $table->tenantForeign('class_id', 'classes');
            $table->integer('roll_no')->nullable();
            $table->enum_check('status', EnrolmentStatus::class)->default(EnrolmentStatus::Active->value);
            $table->date('joined_on');
            $table->date('left_on')->nullable();
            $table->unique(['school_id', 'student_id', 'academic_year_id']);
            $table->checkConstraint('dates_check', 'left_on is null or left_on >= joined_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrolments');
    }
};

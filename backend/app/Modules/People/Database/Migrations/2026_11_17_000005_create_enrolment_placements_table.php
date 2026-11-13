<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The sections an enrolment was in, dated (ARCHITECTURE 3.6): never overlapping, at most one open, and always
     * a section of the enrolment's own year and class.
     */
    public function up(): void
    {
        Schema::create('enrolment_placements', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('enrolment_id', 'enrolments');
            $table->tenantForeign('section_id', 'sections');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->checkConstraint('dates_check', 'ends_on is null or ends_on >= starts_on');
            $table->noOverlappingDates('starts_on', 'ends_on', ['enrolment_id']);
            $table->uniqueWhere('enrolment_placements_one_open', ['school_id', 'enrolment_id'], 'ends_on is null');
            $table->matchingParents('matching_section', 'enrolment_id', 'enrolments', 'section_id', 'sections', ['academic_year_id', 'class_id']);
        });
    }

    public function down(): void
    {
        Schema::table('enrolment_placements', function (Blueprint $table) {
            $table->dropMatchingParents('matching_section');
        });
        Schema::dropIfExists('enrolment_placements');
    }
};

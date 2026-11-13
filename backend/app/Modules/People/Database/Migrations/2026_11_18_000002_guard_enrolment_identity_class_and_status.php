<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What may change on an enrolment once it exists (ARCHITECTURE 3.6):
     *  - never its student or its academic year (a wrong one is a wrong row);
     *  - its class, only as a correction that moves its placement with it (ChangeClass): when the transaction
     *    ends, every placement must still be in a section of the enrolment's year and class. The placement
     *    trigger of 2026_11_17_000005 checks the same pair when a placement is written; this one checks it when
     *    the enrolment is;
     *  - its status together with left_on: an active enrolment has no leaving date, a left or completed one has.
     */
    public function up(): void
    {
        Schema::table('enrolments', function (Blueprint $table) {
            $table->immutableColumns(['student_id', 'academic_year_id']);
            $table->matchingChildren('matching_placements', 'enrolment_placements', 'enrolment_id', 'section_id', 'sections', ['academic_year_id', 'class_id']);
            $table->checkConstraint('status_left_on_check', "(status = 'active') = (left_on is null)");
        });
    }

    public function down(): void
    {
        Schema::table('enrolments', function (Blueprint $table) {
            $table->dropImmutableColumns();
            $table->dropMatchingChildren('matching_placements');
            $table->dropCheckConstraint('status_left_on_check');
        });
    }
};

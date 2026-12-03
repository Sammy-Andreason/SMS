<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C15 (000011 has run and is not edited). An opening balance's charge is issued on the switch-over date and keeps
     * its original due date from the old books, usually earlier (design 3.16): so it ages and is overdue as it was.
     * `issued_not_after_due` holds for every other source. And a student has one opening charge (C15: one opening
     * entry a student, arrears or a credit; the Actions look first, under the student's fee enrolment locks, and this
     * index is the backstop for the charge).
     */
    public function up(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropCheckConstraint('issued_not_after_due');
            $table->checkConstraint('issued_not_after_due', "source = 'opening' or issued_on <= due_on");
            $table->uniqueWhere('fee_charges_opening_once', ['school_id', 'student_id'], "source = 'opening'");
        });
    }

    public function down(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropIndex('fee_charges_opening_once');
            $table->dropCheckConstraint('issued_not_after_due');
            $table->checkConstraint('issued_not_after_due', 'issued_on <= due_on');
        });
    }
};

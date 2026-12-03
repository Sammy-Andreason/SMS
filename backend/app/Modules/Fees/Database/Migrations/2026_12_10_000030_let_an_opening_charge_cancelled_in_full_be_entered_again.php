<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C15 fix round 1, review I1 (000029 has run and is not edited): a student's opening charge cancelled in full no
     * longer counts as their opening entry, so the right amount can be entered again (else the only way up would be a
     * charge by hand, posted as this year's fee income). A partial index cannot see cancellations, so
     * `fee_charges_opening_once` goes; the one-entry rule rests on the Actions' look under the student's fee
     * enrolment locks, as the opening credit's always has.
     */
    public function up(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropIndex('fee_charges_opening_once');
        });
    }

    public function down(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->uniqueWhere('fee_charges_opening_once', ['school_id', 'student_id'], "source = 'opening'");
        });
    }
};

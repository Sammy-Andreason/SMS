<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A family moved to the yearly plan after instalments were charged (accountant answers round 2, review I1): the
     * unpaid instalments are cancelled and the year is charged whole (Actions\MoveToYearlyPlan). A charge is never
     * changed or removed, so the cancelled instalments keep their rows and their months, and "no two schedule charges
     * of one enrolment and head overlap" refused the charge made in their place.
     *
     * - A charge gains `replaces_cancelled` (false, the default, for every charge made until now): true on a plan
     *   charge from the schedule that was made in place of charges cancelled in the same step.
     * - The no-overlap rule now holds among the charges that replace nothing, as before, and, under its own name,
     *   among the charges that do. A replacing charge may so overlap the cancelled charges it replaces; that those are
     *   cancelled in full, in the same transaction, rests on MoveToYearlyPlan under the student's fee enrolment locks
     *   (as the one-opening-entry rule does since 000030).
     *
     * 000011 has run and is not edited.
     */
    public function up(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->boolean('replaces_cancelled')->default(false);
            $table->checkConstraint('replaces_cancelled_on_plan_charge', "not replaces_cancelled or (source = 'schedule' and basis = 'plan')");
        });
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropConstraint('no_overlap');
        });
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->noOverlappingDates('covers_from', 'covers_to', ['enrolment_id', 'fee_head_id'], where: "source = 'schedule' and basis in ('plan', 'once_per_year') and not replaces_cancelled");
            $table->noOverlappingDates('covers_from', 'covers_to', ['enrolment_id', 'fee_head_id'], where: "source = 'schedule' and basis = 'plan' and replaces_cancelled", name: 'replacing_no_overlap');
        });
    }

    public function down(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropConstraint('replacing_no_overlap');
            $table->dropConstraint('no_overlap');
        });
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->noOverlappingDates('covers_from', 'covers_to', ['enrolment_id', 'fee_head_id'], where: "source = 'schedule' and basis in ('plan', 'once_per_year')");
            $table->dropCheckConstraint('replaces_cancelled_on_plan_charge');
            $table->dropColumn('replaces_cancelled');
        });
    }
};

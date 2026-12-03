<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C6 fix round 1.
     *
     * - `fee_charge_adjustments_concession_once` goes (review I1): design 4.4's part cancellation (C10a, C11) reverses a
     *   charge's concession adjustment and writes the concession again for the months kept, on the same charge. A
     *   concession is applied once because it is written only with a new charge, which its own constraints keep from
     *   being made twice; an index predicate cannot ask "not reversed".
     * - A concession may be ended before its first month (approved by mistake): it is kept, ended, with `to_month` the
     *   month before `from_month`, and never applies. The months-in-order CHECK allows exactly that for an ended one,
     *   and the overlap rule leaves such a row out (its range would be empty). The exclusion constraint is dropped by
     *   name (dropConstraint: `alter table … drop constraint if exists fee_concessions_no_overlap`).
     */
    public function up(): void
    {
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->dropIndex('fee_charge_adjustments_concession_once');
        });

        Schema::table('fee_concessions', function (Blueprint $table) {
            $table->dropCheckConstraint('months_in_order');
            $table->checkConstraint('months_in_order', "to_month is null or from_month <= to_month or (status = 'ended' and to_month = from_month - interval '1 month')");
            $table->dropConstraint('no_overlap');
            $table->noOverlappingDates('from_month', 'to_month', ['fee_enrolment_id', 'fee_head_id', 'fee_concession_type_id'], where: "status in ('submitted', 'approved', 'ended') and (to_month is null or to_month >= from_month)");
        });
    }

    public function down(): void
    {
        Schema::table('fee_concessions', function (Blueprint $table) {
            $table->dropConstraint('no_overlap');
            $table->noOverlappingDates('from_month', 'to_month', ['fee_enrolment_id', 'fee_head_id', 'fee_concession_type_id'], where: "status in ('submitted', 'approved', 'ended')");
            $table->dropCheckConstraint('months_in_order');
            $table->checkConstraint('months_in_order', 'to_month is null or from_month <= to_month');
        });

        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->uniqueWhere('fee_charge_adjustments_concession_once', ['school_id', 'fee_charge_id', 'fee_concession_id'], 'reverses_adjustment_id is null and fee_concession_id is not null');
        });
    }
};

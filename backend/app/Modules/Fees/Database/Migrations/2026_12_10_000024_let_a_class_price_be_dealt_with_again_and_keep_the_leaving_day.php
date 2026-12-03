<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C11 fix round 2 (re-review N1, N8, N10; 000022 and 000023 have run and are not edited).
     *
     * - `fee_class_acceptances` loses its uniqueness on (charge, class) (N1, ruling): a correction whose request was
     *   rejected stays (insert-only), and the charge must be corrected again or accepted for the same class, and a
     *   charge moved back to a class it was corrected for before is corrected again (N8). A request is dealt with once
     *   (unique on the request); a second click is the Actions' select-first under the locks. An index on (charge,
     *   class) stays for the lookups. Each correction names what it posted: the charge for a dearer difference
     *   (`difference_charge_id`) or the cancellation of a cheaper one made at once (`fee_charge_adjustment_id`; one
     *   waiting names its request), so a later correction nets against it (N8).
     * - The settlement's mark keeps the day the student left (`left_on`, on the cancellation and on its request), so
     *   the return is the first placement after it, whatever placements follow (N10).
     */
    public function up(): void
    {
        Schema::table('fee_class_acceptances', function (Blueprint $table) {
            $table->dropUnique(['school_id', 'fee_charge_id', 'class_id']);
            $table->index(['school_id', 'fee_charge_id', 'class_id']);
            $table->uniqueWhere('fee_class_acceptances_request_once', ['school_id', 'fee_adjustment_request_id'], 'fee_adjustment_request_id is not null');
            $table->tenantForeign('difference_charge_id', 'fee_charges', nullable: true);
            $table->tenantForeign('fee_charge_adjustment_id', 'fee_charge_adjustments', nullable: true);
            $table->checkConstraint('posted_once', '(difference_charge_id is null) or (fee_charge_adjustment_id is null and fee_adjustment_request_id is null)');
        });

        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->date('left_on')->nullable();
            $table->checkConstraint('left_on_with_leaving', 'left_on is null or leaving_from is not null');
        });

        Schema::table('fee_adjustment_requests', function (Blueprint $table) {
            $table->date('left_on')->nullable();
            $table->checkConstraint('left_on_with_leaving', 'left_on is null or leaving_from is not null');
        });
    }

    public function down(): void
    {
        Schema::table('fee_adjustment_requests', function (Blueprint $table) {
            $table->dropCheckConstraint('left_on_with_leaving');
            $table->dropColumn('left_on');
        });
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->dropCheckConstraint('left_on_with_leaving');
            $table->dropColumn('left_on');
        });
        Schema::table('fee_class_acceptances', function (Blueprint $table) {
            $table->dropCheckConstraint('posted_once');
            $table->dropForeign(['school_id', 'fee_charge_adjustment_id']);
            $table->dropForeign(['school_id', 'difference_charge_id']);
            $table->dropColumn(['fee_charge_adjustment_id', 'difference_charge_id']);
            $table->dropIndex('fee_class_acceptances_request_once');
            $table->dropIndex(['school_id', 'fee_charge_id', 'class_id']);
            $table->unique(['school_id', 'fee_charge_id', 'class_id']);
        });
    }
};

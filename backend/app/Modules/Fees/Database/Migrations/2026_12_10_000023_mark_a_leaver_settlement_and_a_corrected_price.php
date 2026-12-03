<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C11 fix round 1 (review I3, I4, I7; 000022 has run and is not edited).
     *
     * - A leaver's settlement marks its cancellation (`leaving_from`: the first month it took, whole or in part,
     *   whether priced by month or by amount), so a re-admitted student's months are found and re-issued from the
     *   mark alone. On `fee_adjustment_requests` too, since most settlements wait for the principal: the approval
     *   copies it onto the adjustment. A re-issue's cancellation of the months away marks its last month too
     *   (`leaving_to`): a middle range, never offered for re-issue again. A first of month, on a cancellation only,
     *   never on a reversal; `leaving_to` only with `leaving_from`, and not before it. A decided request is frozen whole
     *   (freezeRows), so the mark is fixed with it.
     * - `fee_class_acceptances.corrected`: the class correction was dealt with by posting the difference ("Correct the
     *   price", CorrectClassPrice) rather than accepted as charged; `fee_adjustment_request_id` names the request a
     *   cheaper price waits on, so a rejected request lists the charge again.
     */
    public function up(): void
    {
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->date('leaving_from')->nullable();
            $table->date('leaving_to')->nullable();
            $table->checkConstraint('leaving_first_of_month', '(leaving_from is null or extract(day from leaving_from) = 1) and (leaving_to is null or extract(day from leaving_to) = 1)');
            $table->checkConstraint('leaving_on_a_cancellation', "leaving_from is null or (kind = 'cancellation' and reverses_adjustment_id is null)");
            $table->checkConstraint('leaving_range', 'leaving_to is null or (leaving_from is not null and leaving_to >= leaving_from)');
        });

        Schema::table('fee_adjustment_requests', function (Blueprint $table) {
            $table->date('leaving_from')->nullable();
            $table->checkConstraint('leaving_first_of_month', 'leaving_from is null or extract(day from leaving_from) = 1');
            $table->checkConstraint('leaving_for_a_cancellation', "leaving_from is null or kind = 'cancellation'");
        });

        Schema::table('fee_class_acceptances', function (Blueprint $table) {
            $table->boolean('corrected')->default(false);
            $table->tenantForeign('fee_adjustment_request_id', 'fee_adjustment_requests', nullable: true);
        });
    }

    public function down(): void
    {
        Schema::table('fee_class_acceptances', function (Blueprint $table) {
            $table->dropForeign(['school_id', 'fee_adjustment_request_id']);
            $table->dropColumn(['fee_adjustment_request_id', 'corrected']);
        });
        Schema::table('fee_adjustment_requests', function (Blueprint $table) {
            $table->dropCheckConstraint('leaving_for_a_cancellation');
            $table->dropCheckConstraint('leaving_first_of_month');
            $table->dropColumn('leaving_from');
        });
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->dropCheckConstraint('leaving_range');
            $table->dropCheckConstraint('leaving_on_a_cancellation');
            $table->dropCheckConstraint('leaving_first_of_month');
            $table->dropColumn(['leaving_from', 'leaving_to']);
        });
    }
};

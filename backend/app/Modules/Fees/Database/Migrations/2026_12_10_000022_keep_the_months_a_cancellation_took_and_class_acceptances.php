<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C11 (carry 3, and the Needs attention worklist).
     *
     * - `fee_charge_adjustments.months_from`: the first month a cancellation by month took (it took the months from it
     *   to the charge's last), null for one by amount or of all that was left, and on every other row. So the months a
     *   leaver's settlement cancelled can be re-issued for a re-admitted student (ReissueCancelledMonths, O14) and the
     *   worklist can tell which months are cancelled. A first of month, on a cancellation only (never a reversal).
     *   Rows written before it have none: they are cancellations by amount for the worklist's purposes.
     * - `fee_class_acceptances` (Fact, insert-only): a charge priced for another class than its enrolment's (after
     *   ChangeClass, O9) that the accountant accepted as it is, for the class the enrolment was in then, with a
     *   reason. Once per charge and class; a later class change shows the charge again.
     */
    public function up(): void
    {
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->date('months_from')->nullable();
            $table->checkConstraint('months_from_first_of_month', 'months_from is null or extract(day from months_from) = 1');
            $table->checkConstraint('months_for_a_cancellation', "months_from is null or (kind = 'cancellation' and reverses_adjustment_id is null)");
        });

        Schema::create('fee_class_acceptances', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_charge_id', 'fee_charges');
            $table->tenantForeign('class_id', 'classes');
            $table->text('reason');
            $table->foreignUuid('by_user_id')->constrained('users')->restrictOnDelete();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('by_user_id');

            $table->unique(['school_id', 'fee_charge_id', 'class_id']);

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_class_acceptances');

        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->dropCheckConstraint('months_for_a_cancellation');
            $table->dropCheckConstraint('months_from_first_of_month');
            $table->dropColumn('months_from');
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pilot plan F2.1 (spec 6.1; R29, R43): a plan's discount may have to be earned by paying in time.
     *
     * - A plan term gains `pay_by_days` (null: the discount is taken when the charge is issued, as before), whole days
     *   from 0 to 366, and only on a plan with a discount. A published term stays frozen, days and all, by the
     *   existing `fee_schedule_plan_terms_published` trigger, which refuses any change to its rows.
     * - A charge gains the offer it was issued with (insert-only, like the rest of the row): the discount's amount,
     *   its rate and the last day to pay by. All three or none, and only on a plan charge, always less than the charge.
     *
     * 000005 and 000011 have run and are not edited.
     */
    public function up(): void
    {
        Schema::table('fee_schedule_plan_terms', function (Blueprint $table) {
            $table->smallInteger('pay_by_days')->nullable();
            $table->checkConstraint('pay_by_days_range', 'pay_by_days is null or pay_by_days between 0 and 366');
            $table->checkConstraint('pay_by_needs_rate', 'pay_by_days is null or discount_rate > 0');
        });

        Schema::table('fee_charges', function (Blueprint $table) {
            $table->money('plan_discount_amount', positive: true)->nullable();
            $table->decimal('plan_discount_rate', 9, 6)->nullable();
            $table->date('plan_discount_by')->nullable();
            $table->checkConstraint('plan_discount_offer_complete', '(plan_discount_amount is null) = (plan_discount_rate is null) and (plan_discount_amount is null) = (plan_discount_by is null)');
            $table->checkConstraint('plan_discount_on_plan_charge', "plan_discount_amount is null or (basis = 'plan' and plan_discount_amount < amount)");
            $table->checkConstraint('plan_discount_rate_range', 'plan_discount_rate is null or (plan_discount_rate > 0 and plan_discount_rate < 1)');
        });
    }

    public function down(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropCheckConstraint('plan_discount_rate_range');
            $table->dropCheckConstraint('plan_discount_on_plan_charge');
            $table->dropCheckConstraint('plan_discount_offer_complete');
            $table->dropCheckConstraint('plan_discount_amount_sign');
            $table->dropColumn(['plan_discount_amount', 'plan_discount_rate', 'plan_discount_by']);
        });

        Schema::table('fee_schedule_plan_terms', function (Blueprint $table) {
            $table->dropCheckConstraint('pay_by_needs_rate');
            $table->dropCheckConstraint('pay_by_days_range');
            $table->dropColumn('pay_by_days');
        });
    }
};

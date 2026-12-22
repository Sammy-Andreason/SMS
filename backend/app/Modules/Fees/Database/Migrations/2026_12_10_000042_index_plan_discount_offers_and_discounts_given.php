<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two partial indexes for the school-wide plan discount reads (simplify pass 1, efficiency 10 and 11), each led by
     * `school_id`: the charges with an offer by their last day (PlanDiscountOffers::live() for every student, the
     * ageing by class), and the plan discounts given by the day they took effect (Queries\GivenPlanDiscounts, the
     * plan discounts given report). Neither changes what any read answers.
     */
    public function up(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->indexWhere('fee_charges_plan_discount_by', ['school_id', 'plan_discount_by'], 'plan_discount_amount is not null');
        });
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->indexWhere('fee_charge_adjustments_plan_discount_on', ['school_id', 'effective_on'], "kind = 'plan_discount'");
        });
    }

    public function down(): void
    {
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->dropIndex('fee_charge_adjustments_plan_discount_on');
        });
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropIndex('fee_charges_plan_discount_by');
        });
    }
};

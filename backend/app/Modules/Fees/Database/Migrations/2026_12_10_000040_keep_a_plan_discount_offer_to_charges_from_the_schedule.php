<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pilot plan F2.1 review F3 (b), ruling R160 closed: an offer to earn a plan discount is written only by dues
     * generation, on a plan charge from the schedule. An opening charge takes its head's basis, which can be `plan`,
     * so the basis alone did not keep an offer off it. 000039 has run and is not edited.
     */
    public function up(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropCheckConstraint('plan_discount_on_plan_charge');
            $table->checkConstraint('plan_discount_on_plan_charge', "plan_discount_amount is null or (source = 'schedule' and basis = 'plan' and plan_discount_amount < amount)");
        });
    }

    public function down(): void
    {
        Schema::table('fee_charges', function (Blueprint $table) {
            $table->dropCheckConstraint('plan_discount_on_plan_charge');
            $table->checkConstraint('plan_discount_on_plan_charge', "plan_discount_amount is null or (basis = 'plan' and plan_discount_amount < amount)");
        });
    }
};

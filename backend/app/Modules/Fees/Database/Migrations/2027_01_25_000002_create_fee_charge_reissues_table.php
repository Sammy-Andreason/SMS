<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A charge a re-issue dealt with for a return (owner decision D1, option C; D1 review I1 and M1; Fact,
     * insert-only): written by ReissueCancelledMonths for every charge whose settlement's marks it reversed, whether it
     * cancelled the months away again or not, with the month the student came back. The Away list never offers that
     * charge for that return (Queries\LeaverCharges::awayCharges()). Once a charge and return (the unique key).
     */
    public function up(): void
    {
        Schema::create('fee_charge_reissues', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_charge_id', 'fee_charges');
            $table->date('back_month');

            $table->unique(['school_id', 'fee_charge_id', 'back_month']);
            $table->checkConstraint('back_month_first_day', 'extract(day from back_month) = 1');

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_charge_reissues');
    }
};

<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pilot plan F2.2 (spec 6.1; N9): an adjustment of a charge may be a `plan_discount`, the discount earned by paying
     * in time (SettlePlanDiscount, P23). The kind CHECK of `fee_charge_adjustments` is rebuilt from the enum as it is
     * now. The CHECK that ties a concession id to the kind `concession` already lets any other kind go without one.
     * `fee_adjustment_requests` keeps its CHECK: it is built from AdjustmentKind::requestable(), and nobody asks for a
     * plan discount (ruling R161). 000014 has run and is not edited.
     */
    public function up(): void
    {
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->replaceEnumCheck('kind', AdjustmentKind::class);
        });
    }

    /** The same call: the CHECK is rebuilt from the enum as it is then (and only while no row holds a plan discount). */
    public function down(): void
    {
        $this->up();
    }
};

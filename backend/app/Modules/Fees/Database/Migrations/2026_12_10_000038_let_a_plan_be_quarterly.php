<?php

declare(strict_types=1);

use App\Modules\Fees\FeePlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The three tables whose `plan` column is limited to FeePlan. */
    private const array TABLES = ['fee_schedule_plan_terms', 'fee_plan_instalments', 'fee_enrolment_plans'];

    /**
     * Pilot plan F1.1: a fourth plan, quarterly (four instalments of three months). Each table's plan CHECK is
     * rebuilt from the enum as it is now, as 000033 rebuilt the payment method's. No row is written: a year's
     * calendar made before keeps its fifteen rows until its quarterly rows are added, and a published schedule
     * version with no quarterly term prices it at no discount (PriceVersion::rate). 000005, 000006 and 000009 have
     * run and are not edited.
     */
    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->replaceEnumCheck('plan', FeePlan::class);
            });
        }
    }

    /**
     * The same call: the CHECK is rebuilt from the enum as it is then, so it keeps 'quarterly' while the enum still
     * has it, and drops it once the case is gone (and only while no row holds it).
     */
    public function down(): void
    {
        $this->up();
    }
};

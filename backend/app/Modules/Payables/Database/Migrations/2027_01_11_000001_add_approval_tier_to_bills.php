<?php

declare(strict_types=1);

use App\Modules\Payables\BillApprovalTier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who decides a bill (pilot plan B1.1, spec 3.2): `approval_tier`, set when the bill is submitted (or an opening
     * bill recorded) from its amount against `payables.bill.principal_limit`, `standard` for every bill before. It is
     * held as the rest of the bill is: by `bills_submitted_held` while the bill waits, and by the existing `bills_freeze`
     * once it is approved, rejected or void (neither lists it among what may move, so neither is declared again: N1).
     */
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->enum_check('approval_tier', BillApprovalTier::class)->default(BillApprovalTier::Standard->value);
        });
    }

    public function down(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->dropCheckConstraint('bills_approval_tier_check');
            $table->dropColumn('approval_tier');
        });
    }
};

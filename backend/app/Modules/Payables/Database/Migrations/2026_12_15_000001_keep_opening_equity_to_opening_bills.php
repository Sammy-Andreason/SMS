<?php

declare(strict_types=1);

use App\Modules\Payables\Queries\Schema\BillTriggers;
use App\Platform\Database\Triggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Suppliers' opening bills (design 3.16, 4.4 P12; D46; plan E2b): a bill marked `is_opening` (the column E2a made)
     * has its one line on Opening balance equity, and no other bill has a line there
     * (BillTriggers::openingEquityLine); and whether a bill is an opening bill never changes once it is written
     * (BillTriggers::openingFixed). Voiding a bill (from waiting or approved) needed no change: the CHECKs and the
     * freeze, decision and held triggers already let exactly those two through, with their void details.
     */
    public function up(): void
    {
        BillTriggers::openingEquityLine();
        BillTriggers::openingFixed();
    }

    public function down(): void
    {
        Triggers::drop('bills', BillTriggers::OPENING_FIXED);
        Triggers::drop('bill_lines', BillTriggers::OPENING_EQUITY);
    }
};

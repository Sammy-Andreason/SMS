<?php

declare(strict_types=1);

use App\Modules\Payables\Queries\Schema\BillTriggers;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * An opening bill that waits to be confirmed is not paid, in the database too (Phase E fix-wave re-review m3): the
     * allocation guard (BillTriggers::withinBill) now also refuses an allocation to a bill with `confirmation_required`
     * and no `confirmed_at`, as PayBills does. Reinstalled in place; down() puts the first version back.
     */
    public function up(): void
    {
        BillTriggers::withinBill(confirmedOnly: true);
    }

    public function down(): void
    {
        BillTriggers::withinBill();
    }
};

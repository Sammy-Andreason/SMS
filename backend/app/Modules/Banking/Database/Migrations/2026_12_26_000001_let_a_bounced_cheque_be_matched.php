<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\MoneyLineGuard;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * A bounced cheque is matched by hand (plan F3b, the ruling that refines M3): the deposit line to the voided receipt,
     * the bounce line to its reversal. The Ledger's guard on `bank_matches` is installed again (its function replaced)
     * without its refusal of a journal line of a reversed journal or of a reversal; everything else it holds stays (the
     * line exists in the row's school, on the row's account and side, and is never matched beyond its amount). No row
     * changes.
     */
    public function up(): void
    {
        MoneyLineGuard::install('bank_matches', 'journal_line_id', 'ledger_account_id', 'side', 'amount', 'voided_at');
    }

    /** The refusal is not put back: a match made meanwhile on a cancelled line would stand against it. */
    public function down(): void {}
};

<?php

declare(strict_types=1);

use App\Modules\Banking\BalanceSign;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Completed bank reconciliations (design 3.10; plan F4, D43; Review Focus 3).
     *
     * `bank_reconciliations` (Fact, insert-only): one bank (its details row) reconciled as of a day, the last day of a
     * statement, by CompleteReconciliation: the statement's closing balance and its sign; the books' balance of the bank
     * as of the day and its sign (money columns never go below nothing, so an overdrawn bank in the books is a size and
     * a sign, as the statement's); the receipts and payments in the books not yet on the statement
     * (`uncleared_in_amount`, `uncleared_out_amount`); the statement's money in and out not yet in the books as of the
     * day (`unmatched_in_amount`, `unmatched_out_amount`: a line matched to an entry dated after the day); and the
     * difference, which is always nothing. Who completed it and when. No unique on the day: a reconciliation in doubt
     * (a match it counted undone, or its entry voided) is completed again as a new row, and the latest row for a bank
     * and day stands.
     */
    public function up(): void
    {
        Schema::create('bank_reconciliations', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bank_account_id', 'bank_accounts');
            $table->date('as_of');
            $table->money('statement_balance_amount');
            $table->enum_check('statement_sign', BalanceSign::class);
            $table->money('ledger_balance_amount');
            $table->enum_check('ledger_sign', BalanceSign::class);
            $table->money('uncleared_in_amount');
            $table->money('uncleared_out_amount');
            $table->money('unmatched_in_amount');
            $table->money('unmatched_out_amount');
            $table->money('difference_amount');
            $table->foreignUuid('completed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('completed_at');
            // The FK to the global users table needs an index (check 6); it cannot lead with school_id.
            $table->index('completed_by_user_id');

            $table->index(['school_id', 'bank_account_id', 'as_of']);
            $table->checkConstraint('no_difference', 'difference_amount = 0');
            $table->checkConstraint('ledger_overdrawn_not_zero', "not (ledger_sign = 'overdrawn' and ledger_balance_amount = 0)");

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_reconciliations');
    }
};

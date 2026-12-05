<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The opening balances of the ledger (design 3.16, 4.4 P19; D46; plan L4, M11).
     *
     * `ledger_opening_figures` (Config, audited): the old books' closing trial balance as the accountant typed it, one
     * row per account (control accounts included, which are compared and never posted), on one side; an account with
     * nothing on it has no row. Replaced as a whole by SaveOpeningFigures while the switch-over month is open.
     *
     * `ledger_opening_entries` (Fact, insert-only): one row each time the opening journal is posted, by whom and when;
     * its id is the journal's source id (`ledger.opening`, entry id, `posted`). The entry in force is the one whose
     * journal is not reversed; correcting it is reverse, fix the figures, post again.
     */
    public function up(): void
    {
        Schema::create('ledger_opening_figures', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('account_id', 'ledger_accounts');
            $table->money('debit_amount');
            $table->money('credit_amount');
            $table->unique(['school_id', 'account_id']);

            $table->checkConstraint('one_side', '(debit_amount > 0) <> (credit_amount > 0)');
        });

        Schema::create('ledger_opening_entries', function (Blueprint $table) {
            $table->tenant();
            $table->foreignUuid('posted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('posted_by_user_id');
        });

        Schema::table('ledger_opening_entries', function (Blueprint $table) {
            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_opening_entries');
        Schema::dropIfExists('ledger_opening_figures');
    }
};

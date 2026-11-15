<?php

declare(strict_types=1);

use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The journal triggers as their builders write them now, so a database migrated before the B3 review matches a
     * fresh one: the balance check compares its sums in numeric (the first body overflowed bigint, SQLSTATE 22003,
     * instead of refusing as journal_lines_sum), and the posted-account guard also keeps money kind and the control
     * flag. Each is `create or replace`, so on a fresh database this changes nothing.
     */
    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropLinesSumTo('journals');
            $table->linesSumTo('journal_id', 'journals', 'total_amount', ['debit_amount', 'credit_amount'], minLines: 2);
        });

        JournalTriggers::createPeriodCheck();
        JournalTriggers::createAccountCheck();
        JournalTriggers::createPostedAccountGuard();
    }

    public function down(): void
    {
        // Nothing to undo: the earlier bodies were the same checks, and this migration only rewrote them.
    }
};

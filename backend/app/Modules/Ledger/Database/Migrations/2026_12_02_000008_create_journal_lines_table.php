<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The lines of a posted journal (ARCHITECTURE 4.1; Fact, insert-only). A line has one side, never negative. A
     * journal has at least two lines, its debits equal its credits and both its total (journal_lines_sum, deferred;
     * the Poster sets it immediate after its lines, then deferred again). The journal_lines_account trigger keeps
     * lines on postable, live accounts with the party their account needs; the composite foreign key keeps them on
     * the school's own chart.
     */
    public function up(): void
    {
        Schema::create('journal_lines', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('journal_id', 'journals');
            $table->integer('line_no');
            $table->tenantForeign('account_id', 'ledger_accounts');
            $table->money('debit_amount');
            $table->money('credit_amount');
            $table->enum_check('party_kind', PartyKind::class)->nullable();
            $table->uuid('party_id')->nullable();
            $table->text('memo')->nullable();

            $table->unique(['school_id', 'journal_id', 'line_no']);
            $table->index(['school_id', 'party_kind', 'party_id', 'account_id']);
            $table->checkConstraint('one_side', '(debit_amount > 0) <> (credit_amount > 0)');
            $table->linesSumTo('journal_id', 'journals', 'total_amount', ['debit_amount', 'credit_amount'], minLines: 2);
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->insertOnly();
        });

        JournalTriggers::createAccountCheck();
    }

    public function down(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropLinesSumTo('journals');
        });
        Schema::dropIfExists('journal_lines');
    }
};

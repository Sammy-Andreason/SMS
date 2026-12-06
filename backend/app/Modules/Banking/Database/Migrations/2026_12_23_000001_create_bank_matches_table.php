<?php

declare(strict_types=1);

use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Queries\Schema\MatchTriggers;
use App\Modules\Ledger\Contracts\MoneyLineGuard;
use App\Modules\Ledger\Contracts\Side;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Matches between bank statement lines and journal lines (design 3.10, A9; plan F3a, M2, M3; D45; Review Focus 3).
     *
     * `bank_matches` (Fact, voidable): this much (`amount`) of a statement line paired with a journal line on its
     * bank's ledger account. One deposit can match several receipts, each a row with its own amount. The journal line
     * is a plain uuid with no foreign key (only the Ledger names that table); the row carries the bank's ledger account
     * and the side (debit for money in, credit for money out) so the Ledger's guard (MoneyLineGuard) can hold it to a
     * line of that account and side. How it was made (`method`) and where it stands (`status`): the matcher confirms a
     * match on the same reference and amount at once and proposes one on the same amount within the date window; a
     * match by hand is confirmed at once. Once written it is frozen: a proposal may move to confirmed (who and when set
     * once), and the three void columns are set once together; a voided match is kept and counts for nothing. One
     * standing match per pair of lines.
     *
     * Two row triggers keep the totals: Banking's own `bank_matches_within` (MatchTriggers: a statement line's
     * standing matches within its amount, on its bank and direction, the bank's details row locked first) and the
     * Ledger's `bank_matches_within_journal_line` (a journal line's standing matches within its amount, on its account
     * and side, not cancelled). Both look only in the match's own school.
     */
    public function up(): void
    {
        Schema::create('bank_matches', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bank_statement_line_id', 'bank_statement_lines');
            $table->tenantForeign('bank_account_id', 'bank_accounts');
            $table->tenantForeign('ledger_account_id', 'ledger_accounts');
            $table->enum_check('side', Side::class);
            $table->uuid('journal_line_id');
            $table->money('amount', positive: true);
            $table->enum_check('method', MatchMethod::class);
            $table->enum_check('status', MatchStatus::class);
            $table->foreignUuid('confirmed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('confirmed_by_user_id');
            $table->index('voided_by_user_id');
            $table->index(['school_id', 'journal_line_id']);

            $table->uniqueWhere('bank_matches_line_once', ['school_id', 'bank_statement_line_id', 'journal_line_id'], 'voided_at is null');
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');
            $table->checkConstraint('confirmed_complete', "(status = 'confirmed') = (confirmed_at is not null) and (confirmed_by_user_id is null or confirmed_at is not null)");
            // Only the matcher's same-amount rule proposes; a reference match and a match by hand are confirmed at once.
            $table->checkConstraint('proposed_by_amount', "method = 'auto_amount' or status = 'confirmed'");
            // The matcher confirms on its own only by reference; any other confirmation is a person's.
            $table->checkConstraint('confirmed_by_person', "method = 'auto_reference' or status = 'proposed' or confirmed_by_user_id is not null");
            $table->checkConstraint('confirmed_before_void', 'voided_at is null or confirmed_at is null or confirmed_at <= voided_at');

            $table->freezeRows(
                settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason', 'confirmed_by_user_id', 'confirmed_at'],
                changeable: ['status'],
                when: 'true',
                exitTo: ['status' => [MatchStatus::Confirmed->value]],
            );
        });

        MatchTriggers::within();
        MoneyLineGuard::install('bank_matches', 'journal_line_id', 'ledger_account_id', 'side', 'amount', 'voided_at');
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_matches');
    }
};

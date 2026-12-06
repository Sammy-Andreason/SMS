<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Petty cash (design 3.9, 4.4 P14; D41, D28, D20; plan E4, M6, M7, A4).
     *
     * `petty_cash_vouchers` (Fact, voidable): money spent from a petty cash float account, at most the school's voucher
     * limit, never more than the float holds (RecordPettyCashVoucher, under the float's petty cash lock), on an account a
     * bill may be charged to, under a voucher number unique in the school (PC-, gapless per financial year). Its id is
     * made by the voucher form (design 5.3), and `payload_hash` is what was submitted under it. Its entry date (the
     * journal's) is its spent date, or a later day when that month was closed and the accountant asked (design 5.4).
     * Never changed once recorded but for voiding (the three void columns, set once, together); never removed.
     *
     * `cash_counts` (Fact, insert-only): money counted in a petty cash or cash on hand account at the end of a day, with
     * the ledger's balance as of that day as the screen showed it when the count was entered (`ledger_amount`, with
     * `ledger_below_nothing` when that balance was negative: money columns never go negative). A recount is a new row
     * and the latest of the day stands; the month close works the balance out again when it runs. It posts nothing.
     */
    public function up(): void
    {
        Schema::create('petty_cash_vouchers', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('petty_cash_account_id', 'ledger_accounts');
            $table->text('voucher_no');
            $table->date('spent_on');
            $table->date('entry_date');
            $table->text('payee');
            $table->text('description');
            $table->tenantForeign('expense_account_id', 'ledger_accounts');
            $table->money('amount', positive: true);
            $table->tenantForeign('receipt_file_id', 'files', nullable: true);
            $table->foreignUuid('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->text('payload_hash');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('recorded_by_user_id');
            $table->index('voided_by_user_id');
            $table->index(['school_id', 'petty_cash_account_id', 'entry_date']);

            $table->unique(['school_id', 'voucher_no']);
            $table->checkConstraint('entry_not_before_spent', 'entry_date >= spent_on');
            $table->checkConstraint('payee_given', "btrim(payee) <> ''");
            $table->checkConstraint('description_given', "btrim(description) <> ''");
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason']);
        });

        Schema::create('cash_counts', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('money_account_id', 'ledger_accounts');
            $table->date('counted_on');
            $table->money('counted_amount');
            $table->money('ledger_amount');
            $table->boolean('ledger_below_nothing')->default(false);
            $table->text('note')->nullable();
            $table->foreignUuid('counted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->index('counted_by_user_id');

            $table->unique(['school_id', 'money_account_id', 'counted_on', 'created_at'], 'cash_counts_one_a_moment_unique');
            $table->checkConstraint('below_nothing_not_zero', 'not (ledger_below_nothing and ledger_amount = 0)');

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_counts');
        Schema::dropIfExists('petty_cash_vouchers');
    }
};

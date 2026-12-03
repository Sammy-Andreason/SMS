<?php

declare(strict_types=1);

use App\Modules\Fees\PaymentMethod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Money received (design 3.6; Fact, voidable, A4): one amount, by one method, into one money account, with one
     * bank journal number (or cheque number) and one receipt. Its id is made by the payment form (design 5.3), so a
     * double submit finds it; `payload_hash` is what was submitted under that id. Its lines split it by student
     * (fee_payment_lines); its allocations say which charges each line settled (fee_allocations).
     *
     * Never changed once recorded, but for voiding (C9: the three void columns, set once, together) and its stored
     * receipt (C8: `receipt_file_id`, set once after commit, plan N4); never removed. Its receipt number is unique in
     * the school (gapless per financial year, D28). A bank journal number is used once per receiving account while
     * its payment stands (D18; voiding frees it); a cheque number is left out, since it comes from the payer's cheque
     * book (R6: C7b warns). A reference for every method but cash (D18), and none for cash or an opening credit, whose
     * reference key is the reference normalised (Calculation\BankRefKey). Only an opening credit (C15) has no
     * deposit account. Its entry date (the journal's) is its received date, or a later day when that month was closed
     * and the clerk asked (C7b, D19).
     */
    public function up(): void
    {
        Schema::create('fee_payments', function (Blueprint $table) {
            $table->tenant();
            $table->text('receipt_no');
            $table->tenantForeign('receipt_file_id', 'files', nullable: true);
            $table->date('received_on');
            $table->date('entry_date');
            $table->enum_check('method', PaymentMethod::class);
            $table->tenantForeign('deposit_account_id', 'ledger_accounts', nullable: true);
            $table->text('bank_ref')->nullable();
            $table->text('bank_ref_key')->nullable();
            $table->money('amount', positive: true);
            $table->text('payer_name')->nullable();
            $table->text('note')->nullable();
            $table->foreignUuid('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->text('payload_hash');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('recorded_by_user_id');
            $table->index('voided_by_user_id');
            $table->index(['school_id', 'received_on']);

            $table->unique(['school_id', 'receipt_no']);
            $table->uniqueWhere('fee_payments_bank_ref_once', ['school_id', 'deposit_account_id', 'bank_ref_key'], "voided_at is null and bank_ref_key is not null and method <> 'cheque'");

            $table->checkConstraint('reference_by_method', "(method in ('mbob', 'mpay', 'bank_transfer', 'cheque')) = (bank_ref is not null)");
            $table->checkConstraint('reference_key_with_reference', "(bank_ref is null) = (bank_ref_key is null) and (bank_ref_key is null or bank_ref_key <> '')");
            $table->checkConstraint('deposit_account_unless_opening', "(method = 'opening') = (deposit_account_id is null)");
            $table->checkConstraint('entry_not_before_received', 'entry_date >= received_on');
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason', 'receipt_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_payments');
    }
};

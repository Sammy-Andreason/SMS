<?php

declare(strict_types=1);

use App\Modules\Payables\PayMethod;
use App\Modules\Payables\Queries\Schema\BillTriggers;
use App\Platform\Database\Triggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payments to suppliers (design 3.9, 4.4 P13, 5.2; D39, D28, D20; plan E3, A4; Fact, voidable): one amount of one
     * supplier, by bank transfer or cheque from a bank account (with its transfer or cheque number) or in cash from cash
     * on hand (with none), with what was deducted at source (`withheld_amount`, typed by the accountant, D39), under a
     * payment voucher number unique in the school (PV-, gapless per financial year). Its id is made by the pay form
     * (design 5.3), so a double submit finds it; `payload_hash` is what was submitted under that id. The reference key
     * is the reference normalised (Platform\Support\ReferenceKey). Its entry date (the journal's) is its paid date, or a
     * later day when that month was closed and the accountant asked (design 5.4).
     *
     * Never changed once recorded, but for voiding (the three void columns, set once, together) and its stored voucher
     * (`voucher_file_id`, set once after commit); never removed.
     *
     * Its allocations (bill_payment_allocations; Fact, insert-only) say which bills it paid and how much of each, one per
     * bill; they add up to its amount and the tax deducted (linesSumTo over both, deferred, forced at once by PayBills),
     * since the tax deducted is part of what the supplier is paid. An allocation is of an approved bill of the payment's
     * supplier, never beyond what the bill owes (BillTriggers::withinBill, the bill locked); a voided payment's
     * allocations stay and stop counting, so its bills are owed again. A bill with a payment that stands is never voided
     * (BillTriggers::voidUnpaid).
     */
    public function up(): void
    {
        Schema::create('bill_payments', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('supplier_id', 'suppliers');
            $table->text('voucher_no');
            $table->tenantForeign('voucher_file_id', 'files', nullable: true);
            $table->date('paid_on');
            $table->date('entry_date');
            $table->enum_check('method', PayMethod::class);
            $table->tenantForeign('paid_from_account_id', 'ledger_accounts');
            $table->text('reference')->nullable();
            $table->text('reference_key')->nullable();
            $table->money('amount', positive: true);
            $table->money('withheld_amount')->default(0);
            $table->foreignUuid('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->text('payload_hash');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('recorded_by_user_id');
            $table->index('voided_by_user_id');
            $table->index(['school_id', 'paid_on']);

            $table->unique(['school_id', 'voucher_no']);
            $table->checkConstraint('reference_by_method', "(method = 'cash') = (reference is null)");
            $table->checkConstraint('reference_key_with_reference', "(reference is null) = (reference_key is null) and (reference_key is null or reference_key <> '')");
            $table->checkConstraint('entry_not_before_paid', 'entry_date >= paid_on');
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason', 'voucher_file_id']);
        });

        Schema::create('bill_payment_allocations', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bill_payment_id', 'bill_payments');
            $table->tenantForeign('bill_id', 'bills');
            $table->money('amount', positive: true);

            $table->unique(['school_id', 'bill_payment_id', 'bill_id']);
            $table->linesSumTo('bill_payment_id', 'bill_payments', ['amount', 'withheld_amount'], ['amount']);

            $table->insertOnly();
        });

        BillTriggers::withinBill();
        BillTriggers::voidUnpaid();
    }

    public function down(): void
    {
        Triggers::drop('bills', BillTriggers::VOID_UNPAID);
        Schema::table('bill_payment_allocations', function (Blueprint $table) {
            $table->dropLinesSumTo('bill_payments');
        });
        Schema::dropIfExists('bill_payment_allocations');
        Schema::dropIfExists('bill_payments');
    }
};

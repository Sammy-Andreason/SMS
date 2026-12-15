<?php

declare(strict_types=1);

use App\Modules\Fees\DepositKind;
use App\Modules\Fees\PaymentMethod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A student's security deposit (pilot plan B2.2a; spec 4.2; Fact, voidable): money the school holds for the family
     * until it is given back or used, never income. Received (RecordDeposit, P24: the money account against Security
     * deposits held for the student) or brought from the old books (`opening`, P25, which has no money account). Its id
     * is the deposit form's (design 5.3), and `payload_hash` what was submitted under it. Numbered from its own gapless
     * counter (`DEP-`), unique in the school.
     *
     * Never changed once recorded but for voiding (the three void columns, set once, together). A bank journal number is
     * used once per student and receiving account while the deposit stands (the student is in the index: siblings'
     * deposits paid in one transfer share it, R22); a cheque number is left out (R6). The same number on a fee receipt
     * or on another student's deposit is RecordDeposit's check, not the index's. A reference for every method but cash
     * and opening, its key the reference normalised (Calculation\BankRefKey), as on fee_payments.
     */
    public function up(): void
    {
        Schema::create('fee_deposits', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->enum_check('kind', DepositKind::class);
            $table->money('amount', positive: true);
            $table->date('received_on');
            $table->date('entry_date');
            $table->enum_check('method', PaymentMethod::class, 'forDeposits');
            $table->tenantForeign('deposit_account_id', 'ledger_accounts', nullable: true);
            $table->text('bank_ref')->nullable();
            $table->text('bank_ref_key')->nullable();
            $table->boolean('same_transfer')->default(false);
            $table->text('receipt_no');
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

            $table->unique(['school_id', 'receipt_no']);
            $table->uniqueWhere('fee_deposits_bank_ref_once', ['school_id', 'deposit_account_id', 'bank_ref_key', 'student_id'], "voided_at is null and bank_ref_key is not null and method <> 'cheque'");
            $table->uniqueWhere('fee_deposits_opening_once', ['school_id', 'student_id'], "kind = 'opening' and voided_at is null");

            $table->checkConstraint('opening_by_method', "(kind = 'opening') = (method = 'opening')");
            $table->checkConstraint('deposit_account_unless_opening', "(kind = 'opening') = (deposit_account_id is null)");
            $table->checkConstraint('reference_by_method', "(method in ('mbob', 'mpay', 'bank_transfer', 'cheque')) = (bank_ref is not null)");
            $table->checkConstraint('reference_key_with_reference', "(bank_ref is null) = (bank_ref_key is null) and (bank_ref_key is null or bank_ref_key <> '')");
            $table->checkConstraint('entry_not_before_received', 'entry_date >= received_on');
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_deposits');
    }
};

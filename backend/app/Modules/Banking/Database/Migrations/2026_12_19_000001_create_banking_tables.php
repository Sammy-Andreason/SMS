<?php

declare(strict_types=1);

use App\Modules\Banking\AdjustmentDirection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Banking (design 3.10, 4.4 P15 to P17; plan F1, M12, A4).
     *
     * `bank_accounts` (Master): the details of one bank of the school's chart (a ledger account of money kind bank), one
     * row per account (EnsureBankAccounts makes it): the bank's name, the branch, the account number (encrypted by the
     * model's cast, so `text`; never shown, its ending kept in clear beside it), and the statement format (F2: the
     * parser and its column map). Archived, never deleted.
     *
     * `money_transfers` (Fact, voidable): money moved from one money account of the school to another (bank to bank,
     * cash banked, a petty cash top-up), never to itself. Its id is made by the transfer form (design 5.3) and
     * `payload_hash` is what was submitted under it; `reference_key` is the bank's reference as the matcher reads it
     * (ReferenceKey). Its entry date is its transfer date, or a later day when that month was closed and the
     * accountant asked (design 5.4). Never changed once recorded but for voiding (the three void columns, set once,
     * together); never removed.
     *
     * `bank_adjustments` (Fact, voidable): what the bank did on its own, a charge (money out) or interest (money in),
     * against a counter account that is neither a money nor a control account. Same tail as a transfer.
     */
    public function up(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('ledger_account_id', 'ledger_accounts');
            $table->text('bank_name');
            $table->text('branch')->nullable();
            $table->text('account_no')->nullable();
            $table->text('account_no_last4')->nullable();
            $table->text('parser_key')->default('mapped');
            $table->jsonb('parser_options')->default('{}');
            $table->timestampTz('archived_at')->nullable();

            $table->unique(['school_id', 'ledger_account_id']);
            $table->checkConstraint('bank_name_given', "btrim(bank_name) <> ''");
        });

        Schema::create('money_transfers', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('from_account_id', 'ledger_accounts');
            $table->tenantForeign('to_account_id', 'ledger_accounts');
            $table->date('transferred_on');
            $table->date('entry_date');
            $table->money('amount', positive: true);
            $table->text('reference')->nullable();
            $table->text('reference_key')->nullable();
            $table->text('description');
            $table->foreignUuid('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->text('payload_hash');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('recorded_by_user_id');
            $table->index('voided_by_user_id');
            $table->index(['school_id', 'transferred_on']);

            $table->checkConstraint('accounts_differ', 'from_account_id <> to_account_id');
            $table->checkConstraint('entry_not_before_transferred', 'entry_date >= transferred_on');
            $table->checkConstraint('description_given', "btrim(description) <> ''");
            $table->checkConstraint('reference_key_with_reference', '(reference is null) = (reference_key is null)');
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason']);
        });

        Schema::create('bank_adjustments', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bank_ledger_account_id', 'ledger_accounts');
            $table->date('entry_date');
            $table->enum_check('direction', AdjustmentDirection::class);
            $table->tenantForeign('counter_account_id', 'ledger_accounts');
            $table->money('amount', positive: true);
            $table->text('description');
            $table->foreignUuid('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->text('payload_hash');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            $table->index('recorded_by_user_id');
            $table->index('voided_by_user_id');
            $table->index(['school_id', 'entry_date']);

            $table->checkConstraint('accounts_differ', 'bank_ledger_account_id <> counter_account_id');
            $table->checkConstraint('description_given', "btrim(description) <> ''");
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_adjustments');
        Schema::dropIfExists('money_transfers');
        Schema::dropIfExists('bank_accounts');
    }
};

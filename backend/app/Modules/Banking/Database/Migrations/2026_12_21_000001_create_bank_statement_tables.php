<?php

declare(strict_types=1);

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\StatementImportStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bank statements (design 3.10; plan F2, D44; Review Focus 2 and 9).
     *
     * `bank_statements` (Fact): one statement file imported for one bank account (its details row, `bank_accounts`):
     * the period its lines cover, the opening and closing balances (each an amount with its sign, credit or overdrawn,
     * as money columns never go below nothing), the stored file and its SHA-256, who imported it and when, how many
     * lines the file held and how many of them were new. The same file is imported once per account (`file_sha256`
     * unique). Frozen whole once written.
     *
     * `bank_statement_lines` (Fact, insert-only): each line the statement added: the bank's date, what it says, its
     * reference and the reference's key (ReferenceKey, as the matcher compares it), money in or money out (exactly one
     * above nothing), the running balance the bank printed (with its sign) when the format has one, and `line_hash`
     * (Calculation\LineHash). A line already imported with an earlier, overlapping statement is not added again
     * (`line_hash` unique per account; the import inserts ON CONFLICT DO NOTHING).
     *
     * `bank_statement_imports` (Draft): a statement of more than 500 lines, stored and waiting for
     * ImportBankStatementJob, with the balances the accountant typed (when the format has no balance cells); then
     * imported (its statement) or failed, its errors (row => messages) for the person who imported it.
     */
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bank_account_id', 'bank_accounts');
            $table->date('period_from');
            $table->date('period_to');
            $table->money('opening_balance_amount');
            $table->enum_check('opening_sign', BalanceSign::class);
            $table->money('closing_balance_amount');
            $table->enum_check('closing_sign', BalanceSign::class);
            $table->tenantForeign('file_id', 'files');
            $table->text('file_sha256');
            $table->foreignUuid('imported_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('imported_at');
            $table->integer('line_count');
            $table->integer('new_line_count');
            $table->index('imported_by_user_id');

            $table->unique(['school_id', 'bank_account_id', 'file_sha256']);
            $table->unique(['school_id', 'file_id']);
            $table->index(['school_id', 'bank_account_id', 'period_to']);
            $table->checkConstraint('period_in_order', 'period_to >= period_from');
            $table->checkConstraint('line_counts', 'line_count > 0 and new_line_count >= 0 and new_line_count <= line_count');

            $table->freezeRows();
        });

        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bank_statement_id', 'bank_statements');
            $table->tenantForeign('bank_account_id', 'bank_accounts');
            $table->integer('line_no');
            $table->date('txn_date');
            $table->text('description');
            $table->text('reference')->nullable();
            $table->text('reference_key')->nullable();
            $table->money('money_in_amount');
            $table->money('money_out_amount');
            $table->money('balance_amount')->nullable();
            $table->enum_check('balance_sign', BalanceSign::class)->nullable();
            $table->text('line_hash');

            $table->unique(['school_id', 'bank_account_id', 'line_hash']);
            $table->unique(['school_id', 'bank_statement_id', 'line_no']);
            $table->index(['school_id', 'bank_account_id', 'txn_date']);
            $table->checkConstraint('one_amount', '(money_in_amount > 0) <> (money_out_amount > 0)');
            $table->checkConstraint('line_no_positive', 'line_no > 0');
            $table->checkConstraint('balance_with_sign', '(balance_amount is null) = (balance_sign is null)');
            $table->checkConstraint('reference_key_with_reference', 'reference_key is null or reference is not null');

            $table->insertOnly();
        });

        Schema::create('bank_statement_imports', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bank_account_id', 'bank_accounts');
            $table->tenantForeign('file_id', 'files');
            $table->text('file_sha256');
            $table->money('opening_balance_amount')->nullable();
            $table->enum_check('opening_sign', BalanceSign::class)->nullable();
            $table->money('closing_balance_amount')->nullable();
            $table->enum_check('closing_sign', BalanceSign::class)->nullable();
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum_check('status', StatementImportStatus::class);
            $table->jsonb('errors')->default('{}');
            $table->tenantForeign('bank_statement_id', 'bank_statements', nullable: true);
            $table->index('uploaded_by_user_id');

            $table->index(['school_id', 'bank_account_id', 'status']);
            $table->checkConstraint('balances_together', '(opening_balance_amount is null) = (opening_sign is null) and (closing_balance_amount is null) = (closing_sign is null) and (opening_balance_amount is null) = (closing_balance_amount is null)');
            $table->checkConstraint('imported_with_statement', "(status = 'imported') = (bank_statement_id is not null)");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_imports');
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
    }
};

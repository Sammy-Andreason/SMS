<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\OutstandingDirection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A bank's outstanding items at switch-over (Phase F review I-3, ruling).
     *
     * `ledger_outstanding_lists` (Fact, voidable): one bank's statement balance on the switch-over day (an amount and
     * its side: debit in credit, credit overdrawn) and who recorded the list, when. Its items post one journal each and
     * the list one more, kind opening, for their net (RecordOutstandingItems); a void reverses them all
     * (VoidOutstandingItems). One standing per bank. Frozen once written but for the void.
     *
     * `ledger_outstanding_items` (Fact, insert-only): the list's cheques written and not yet presented (out) and
     * deposits not yet credited (in): the day of the old books, the bank's reference, what it was, the amount. Each
     * item's id is its journal's source id (`ledger.outstanding_item`, id, `posted`).
     */
    public function up(): void
    {
        Schema::create('ledger_outstanding_lists', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('account_id', 'ledger_accounts');
            $table->money('statement_amount');
            $table->enum_check('statement_side', Side::class);
            $table->foreignUuid('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FKs to the global users table need an index each (check 6); they cannot lead with school_id.
            $table->index('recorded_by_user_id');
            $table->index('voided_by_user_id');

            $table->uniqueWhere('ledger_outstanding_lists_bank_once', ['school_id', 'account_id'], 'voided_at is null');
            $table->checkConstraint('void_complete', '(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason']);
        });

        Schema::create('ledger_outstanding_items', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('outstanding_list_id', 'ledger_outstanding_lists');
            $table->integer('line_no');
            $table->date('item_date');
            $table->text('reference')->nullable();
            $table->text('description');
            $table->enum_check('direction', OutstandingDirection::class);
            $table->money('amount', positive: true);
            $table->unique(['school_id', 'outstanding_list_id', 'line_no']);

            $table->checkConstraint('description_given', "btrim(description) <> ''");
        });

        Schema::table('ledger_outstanding_items', function (Blueprint $table) {
            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_outstanding_items');
        Schema::dropIfExists('ledger_outstanding_lists');
    }
};

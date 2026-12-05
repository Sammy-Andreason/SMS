<?php

declare(strict_types=1);

use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Queries\Schema\BillTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Supplier bills (design 3.9, 4.4 P11, 6.3; D37, D38, D40; plan E2a, M8, M9; Master, approvable, voidable once
     * approved). A bill is the accountant's draft (its supplier, the supplier's own number, the bill date, when it is
     * due, a description, its lines and the photo of the paper bill) until it is submitted: at or below the school's
     * approval limit it is approved at once under the submitter's name, above it the principal decides (never its
     * maker). Approval posts it (P11) on `entry_date`: the bill date while its month is open, else the day it was
     * approved; the bill date stays for ageing. `is_opening` marks a bill owed at the switch-over (E2b).
     *
     * Each status is held by a CHECK: a draft is neither submitted nor decided; a submitted one waits; an approved or
     * rejected one is decided so; a void one was never rejected. `entry_date` is set exactly when it was approved (so
     * also once a bill approved is voided). An approved bill changes only to void, with its void details set once (the
     * freeze trigger); a rejected one never changes (BillTriggers::rejectedFinal: the freeze alone would let it exit
     * to void too); what the decision covers (the supplier, the amount) never changes once decided (approvable). A
     * supplier's own bill number is on one standing bill of theirs only.
     *
     * Lines (bill_lines; Draft) are rewritten while the bill is a draft only (BillTriggers::linesOfOpenBill), each on an
     * account (an expense, or an asset for equipment: SaveBill checks which), with a description and a positive
     * amount; a bill has a line or more and its lines add up to its total (linesSumTo, deferred, forced at once by
     * SaveBill and CopyBill).
     */
    public function up(): void
    {
        Schema::create('bills', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('supplier_id', 'suppliers');
            $table->text('supplier_bill_no')->nullable();
            $table->date('bill_date');
            $table->date('due_on');
            $table->text('description');
            $table->money('total_amount', positive: true);
            $table->tenantForeign('photo_file_id', 'files', nullable: true);
            $table->enum_check('status', BillStatus::class);
            $table->date('entry_date')->nullable();
            $table->boolean('is_opening')->default(false);
            $table->approvable(decides: ['supplier_id', 'total_amount']);
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('voided_by_user_id');
            $table->index(['school_id', 'status']);
            $table->index(['school_id', 'due_on']);

            $table->uniqueWhere('bills_supplier_bill_no_once', ['school_id', 'supplier_id', 'supplier_bill_no'], "status not in ('void', 'rejected') and supplier_bill_no is not null");
            $table->checkConstraint('due_not_before_bill', 'due_on >= bill_date');
            $table->checkConstraint('submitted_complete', '(submitted_by_user_id is null) = (submitted_at is null)');
            $table->checkConstraint('status_as_decided', "case status
                when 'draft' then decision is null and submitted_by_user_id is null
                when 'submitted' then decision is null and submitted_by_user_id is not null
                when 'approved' then decision is not distinct from 'approved'
                when 'rejected' then decision is not distinct from 'rejected'
                else decision is distinct from 'rejected' end");
            $table->checkConstraint('entry_when_approved', "(entry_date is not null) = (decision is not distinct from 'approved')");
            $table->checkConstraint('void_complete', "(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null) and (voided_at is not null) = (status = 'void')");
            $table->checkConstraint('supplier_bill_no_text', "supplier_bill_no is null or btrim(supplier_bill_no) <> ''");

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason'], changeable: ['status'], when: "old.status in ('approved', 'rejected', 'void')", exitTo: ['status' => ['void']]);
        });

        Schema::create('bill_lines', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('bill_id', 'bills');
            $table->integer('line_no');
            $table->tenantForeign('expense_account_id', 'ledger_accounts');
            $table->text('description');
            $table->money('amount', positive: true);

            $table->unique(['school_id', 'bill_id', 'line_no']);
            $table->linesSumTo('bill_id', 'bills', 'total_amount', ['amount']);
        });

        BillTriggers::rejectedFinal();
        BillTriggers::linesOfOpenBill();
    }

    public function down(): void
    {
        Schema::table('bill_lines', function (Blueprint $table) {
            $table->dropLinesSumTo('bills');
        });
        Schema::dropIfExists('bill_lines');
        Schema::dropIfExists('bills');
    }
};

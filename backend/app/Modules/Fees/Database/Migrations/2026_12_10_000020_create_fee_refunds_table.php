<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\Schema\SettlementTriggers;
use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\RefundStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A refund of advance (design 3.6, 4.4 P10, 6.3; D25; plan N4; Master, approvable, voidable): of one payment line's
     * money held in advance, to that line's student, an amount, with its reason, asked by the accountant and decided
     * by the principal (never its maker, D34). Once approved it is marked paid: how (`method`), from which money
     * account, with the transfer's or cheque's number (`reference`, none for cash), on which day (`paid_on`), under
     * its voucher number (gapless per financial year, D28); only then does it post (P10). Until it is paid, none of
     * those is set; the method is chosen when it is paid. A void (with its reason, by whom, when: set once, together)
     * ends it from submitted, approved or paid; a paid one's journal is reversed.
     *
     * Its status is the Actions' to move (RefundStatus), each move held by a CHECK: decided as it says, paid with
     * every paid detail, voided with every void detail. A paid refund never changes but by its void, and a void one
     * never changes (the freeze trigger, with `void` its only exit); what the decision covers (the student, the line,
     * the amount) never changes once decided (approvable).
     *
     * The line's student is the refund's (a foreign key to the line carrying it: fee_payment_lines gains the unique
     * it points at). A refund that holds its part of the line (not rejected or void) counts against the line with its
     * allocations in force, now in both checks (SettlementTriggers), and is of a payment that stands; and a payment
     * is voided only while none holds part of its lines.
     */
    public function up(): void
    {
        Schema::table('fee_payment_lines', function (Blueprint $table) {
            $table->unique(['school_id', 'id', 'student_id'], 'fee_payment_lines_student_unique');
        });

        Schema::create('fee_refunds', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->tenantForeign('fee_payment_line_id', 'fee_payment_lines');
            $table->money('amount', positive: true);
            $table->enum_check('method', RefundMethod::class)->nullable();
            $table->tenantForeign('paid_from_account_id', 'ledger_accounts', nullable: true);
            $table->text('reference')->nullable();
            $table->text('voucher_no')->nullable();
            $table->date('paid_on')->nullable();
            $table->text('reason');
            $table->enum_check('status', RefundStatus::class);
            $table->approvable(decides: ['student_id', 'fee_payment_line_id', 'amount']);
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('voided_by_user_id');

            $table->foreign(['school_id', 'fee_payment_line_id', 'student_id'], 'fee_refunds_line_student_foreign')
                ->references(['school_id', 'id', 'student_id'])->on('fee_payment_lines')->restrictOnDelete();
            $table->index(['school_id', 'fee_payment_line_id', 'student_id'], 'fee_refunds_line_student_index');
            $table->index(['school_id', 'status']);
            $table->unique(['school_id', 'voucher_no']);

            $table->checkConstraint('submitted_by_maker', 'submitted_by_user_id is not null and submitted_at is not null');
            $table->checkConstraint('status_as_decided', "case status when 'submitted' then decision is null when 'rejected' then decision is not distinct from 'rejected' when 'void' then decision is distinct from 'rejected' else decision is not distinct from 'approved' end");
            // Paid: all of its paid details, and only a paid refund (or one voided after it was paid) has them.
            $table->checkConstraint('paid_complete', '(paid_on is null) = (voucher_no is null) and (paid_on is null) = (method is null) and (paid_on is null) = (paid_from_account_id is null) and (method is not null or reference is null)');
            $table->checkConstraint('paid_as_marked', "(status = 'paid') <= (paid_on is not null) and (paid_on is null or status in ('paid', 'void'))");
            $table->checkConstraint('reference_by_method', "method is null or (method <> 'cash') = (reference is not null and reference <> '')");
            $table->checkConstraint('void_complete', "(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null) and (voided_at is not null) = (status = 'void')");

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason'], changeable: ['status'], when: "old.status = 'paid'", exitTo: ['status' => ['void']]);
        });

        SettlementTriggers::createAllocationChecks();
        SettlementTriggers::createRefundChecks();
    }

    public function down(): void
    {
        SettlementTriggers::dropRefundChecks();
        SettlementTriggers::createAllocationChecks(withRefunds: false);
        Schema::dropIfExists('fee_refunds');
        Schema::table('fee_payment_lines', function (Blueprint $table) {
            $table->dropUnique('fee_payment_lines_student_unique');
        });
    }
};

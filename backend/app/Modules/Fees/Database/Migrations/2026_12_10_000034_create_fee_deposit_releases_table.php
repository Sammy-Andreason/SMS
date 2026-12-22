<?php

declare(strict_types=1);

use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Queries\Schema\DepositTriggers;
use App\Modules\Fees\RefundMethod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A release of a student's security deposit (pilot plan B2.4b, B2.5; spec 4.1, 4.2; Master, approvable, voidable):
     * up to three parts, each nothing or more and together above nothing: a refund to the family, a part kept for
     * damages (P21 on approval) and a part used for the student's fees (on approval a fee payment of method `deposit`,
     * named in `fee_payment_id`, and P22), with its reason; asked by the accountant on `requested_on` and decided by
     * the principal, never its maker. `entry_date` is the day P21 and P22 posted, set when it is approved and only
     * then. The refund part is marked paid later (B2.5: `paid_on`, `paid_at`, how, from which money account, the
     * reference, its `RF-` number) and only a release with a refund part is; a void (with its reason, by whom, when)
     * ends it.
     *
     * What the decision covers (the student and the three parts) never changes once decided (approvable). From the
     * decision on (approved, paid, rejected or void) nothing changes but the status and the paid and void columns, each
     * set once (the freeze trigger), so `entry_date`, `reason` and `fee_payment_id` are frozen for a release that ends
     * at approved or rejected too (B2.4b review F4). Its moves are approved to paid, approved to void and paid to void
     * (B2.5, R37: a paid release may be voided, as a fee payment is); the way back is shut by the CHECKs: `paid_as_marked`
     * and `void_complete`. A release voided before it was paid is never marked paid afterwards (B2.5 review F2a,
     * DepositTriggers::createPaidAfterVoidCheck()). The trigger `fee_deposits_held` (DepositTriggers) keeps every part
     * of the releases that hold within the student's deposits not voided. Follow-ups 000035 to 000037 were folded in
     * here before the branch reached main (not-done list, item D).
     */
    public function up(): void
    {
        Schema::create('fee_deposit_releases', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->money('refund_amount');
            $table->money('damages_amount');
            $table->money('fees_amount');
            $table->text('reason');
            $table->enum_check('status', DepositReleaseStatus::class);
            $table->date('requested_on');
            $table->date('entry_date')->nullable();
            $table->tenantForeign('fee_payment_id', 'fee_payments', nullable: true);
            $table->date('paid_on')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->enum_check('method', RefundMethod::class)->nullable();
            $table->tenantForeign('paid_from_account_id', 'ledger_accounts', nullable: true);
            $table->text('reference')->nullable();
            $table->text('refund_no')->nullable();
            $table->approvable(decides: ['student_id', 'refund_amount', 'damages_amount', 'fees_amount']);
            $table->timestampTz('voided_at')->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('voided_by_user_id');

            $table->index(['school_id', 'status']);
            $table->unique(['school_id', 'refund_no']);
            $table->unique(['school_id', 'fee_payment_id']);

            $table->checkConstraint('parts_add_up', 'refund_amount + damages_amount + fees_amount > 0');
            $table->checkConstraint('submitted_by_maker', 'submitted_by_user_id is not null and submitted_at is not null');
            $table->checkConstraint('status_as_decided', "case status when 'requested' then decision is null when 'rejected' then decision is not distinct from 'rejected' when 'void' then decision is distinct from 'rejected' else decision is not distinct from 'approved' end");
            $table->checkConstraint('approved_has_entry', "(entry_date is null) = (decision is distinct from 'approved')");
            $table->checkConstraint('fees_payment_with_fees_part', 'fee_payment_id is null or fees_amount > 0');
            $table->checkConstraint('paid_complete', '(paid_on is null) = (refund_no is null) and (paid_on is null) = (method is null) and (paid_on is null) = (paid_from_account_id is null) and (paid_on is null) = (paid_at is null) and (method is not null or reference is null)');
            $table->checkConstraint('paid_as_marked', "(status = 'paid') <= (paid_on is not null) and (paid_on is null or status in ('paid', 'void'))");
            $table->checkConstraint('reference_by_method', "method is null or (method <> 'cash') = (reference is not null and reference <> '')");
            $table->checkConstraint('paid_only_with_refund', 'paid_on is null or refund_amount > 0');
            $table->checkConstraint('void_complete', "(voided_at is null) = (voided_by_user_id is null) and (voided_at is null) = (void_reason is null) and (voided_at is not null) = (status = 'void')");

            $table->freezeRows(
                settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason', 'paid_on', 'paid_at', 'method', 'paid_from_account_id', 'reference', 'refund_no'],
                changeable: ['status'],
                when: "old.status in ('approved', 'paid', 'rejected', 'void')",
            );
        });

        DepositTriggers::createHeldCheck();
        DepositTriggers::createPaidAfterVoidCheck();
    }

    public function down(): void
    {
        DepositTriggers::dropPaidAfterVoidCheck();
        DepositTriggers::dropHeldCheck();
        Schema::dropIfExists('fee_deposit_releases');
    }
};

<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A request to cancel or write off a charge, waiting for the principal (design 3.6, 6.3; plan N3, ruling R1;
     * Master, approvable): of a charge, a kind (cancellation or write-off), the gross amount it takes off the charge,
     * for a cancellation of later months the first of them (`months_from`), its reason and its status. Approval inserts
     * the adjustment (which names the request) and posts it; a submitted or rejected request never touches the fact
     * table. A charge has one submitted request at a time, and a decided request never changes: the decision covers
     * the charge, the kind, the amount and the month, and the freeze trigger keeps every column once it is decided.
     *
     * On fee_charge_adjustments (C6 left `fee_adjustment_request_id` a bare uuid for this):
     * - the request's foreign key, carrying the charge, the kind and the amount: the adjustment an approval writes is
     *   the request's own, on its charge, of its kind and amount;
     * - a request is applied once: only the cancellation or write-off row names it (reversals do not), unique;
     * - a reversing row is of the charge, kind and amount of the row it reverses (review C6 M6): the self foreign key
     *   is widened to carry them.
     */
    public function up(): void
    {
        Schema::create('fee_adjustment_requests', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_charge_id', 'fee_charges');
            $table->enum_check('kind', AdjustmentKind::class, 'requestable');
            $table->money('amount', positive: true);
            $table->date('months_from')->nullable();
            $table->text('reason');
            $table->enum_check('status', AdjustmentRequestStatus::class);
            $table->approvable(decides: ['fee_charge_id', 'kind', 'amount', 'months_from']);

            // What an adjustment's foreign key points at: the request with its charge, kind and amount.
            $table->unique(['school_id', 'fee_charge_id', 'kind', 'amount', 'id']);
            $table->uniqueWhere('fee_adjustment_requests_one_open', ['school_id', 'fee_charge_id'], "status = 'submitted'");
            $table->checkConstraint('months_from_first_of_month', 'months_from is null or extract(day from months_from) = 1');
            $table->checkConstraint('months_for_a_cancellation', "months_from is null or kind = 'cancellation'");
            // Always submitted, by its maker; approved and rejected exactly as decided.
            $table->checkConstraint('submitted_by_maker', 'submitted_by_user_id is not null and submitted_at is not null');
            $table->checkConstraint('status_as_decided', "(status = 'approved') = (decision is not distinct from 'approved') and (status = 'rejected') = (decision is not distinct from 'rejected')");

            $table->freezeRows(when: "old.status <> 'submitted'");
        });

        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->foreign(['school_id', 'fee_charge_id', 'kind', 'amount', 'fee_adjustment_request_id'], 'fee_charge_adjustments_request_foreign')
                ->references(['school_id', 'fee_charge_id', 'kind', 'amount', 'id'])->on('fee_adjustment_requests')->restrictOnDelete();
            $table->index(['school_id', 'fee_charge_id', 'kind', 'amount', 'fee_adjustment_request_id'], 'fee_charge_adjustments_request_index');
            $table->uniqueWhere('fee_charge_adjustments_request_once', ['school_id', 'fee_adjustment_request_id'], 'reverses_adjustment_id is null and fee_adjustment_request_id is not null');
            $table->checkConstraint('reversal_names_no_request', 'reverses_adjustment_id is null or fee_adjustment_request_id is null');

            $table->unique(['school_id', 'fee_charge_id', 'kind', 'amount', 'id'], 'fee_charge_adjustments_reversible_unique');
            $table->foreign(['school_id', 'fee_charge_id', 'kind', 'amount', 'reverses_adjustment_id'], 'fee_charge_adjustments_reverses_same_foreign')
                ->references(['school_id', 'fee_charge_id', 'kind', 'amount', 'id'])->on('fee_charge_adjustments')->restrictOnDelete();
            $table->index(['school_id', 'fee_charge_id', 'kind', 'amount', 'reverses_adjustment_id'], 'fee_charge_adjustments_reverses_same_index');
        });
    }

    public function down(): void
    {
        Schema::table('fee_charge_adjustments', function (Blueprint $table) {
            $table->dropForeign('fee_charge_adjustments_reverses_same_foreign');
            $table->dropIndex('fee_charge_adjustments_reverses_same_index');
            $table->dropUnique('fee_charge_adjustments_reversible_unique');
            $table->dropCheckConstraint('reversal_names_no_request');
            $table->dropIndex('fee_charge_adjustments_request_once');
            $table->dropForeign('fee_charge_adjustments_request_foreign');
            $table->dropIndex('fee_charge_adjustments_request_index');
        });

        Schema::dropIfExists('fee_adjustment_requests');
    }
};

<?php

declare(strict_types=1);

use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\ConcessionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A concession on one head of one student's fees (design 3.5, D11; Master, approvable): of a type, a percent of
     * each charge (`rate`, from 0 to 1) or a fixed amount per month (`amount`), from a month and, when it ends, to a
     * month (both firsts of months, `to_month` included), with its reason and its status. Proposed by the accountant,
     * decided by the principal, never by its maker (D34). The decision covers who it is for, the head, the type, the
     * method, the rate or amount and the start month; the status and `to_month` stay for the Actions (ending one
     * sets them). A correction is a new concession. Two concessions of one type on one head of a fee enrolment, not
     * rejected, never overlap in their months.
     */
    public function up(): void
    {
        Schema::create('fee_concessions', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_enrolment_id', 'fee_enrolments');
            $table->tenantForeign('fee_concession_type_id', 'fee_concession_types');
            $table->tenantForeign('fee_head_id', 'fee_heads');
            $table->enum_check('method', ConcessionMethod::class);
            $table->decimal('rate', 9, 6)->nullable();
            $table->money('amount', positive: true)->nullable();
            $table->date('from_month');
            $table->date('to_month')->nullable();
            $table->text('reason');
            $table->enum_check('status', ConcessionStatus::class);
            $table->approvable(decides: ['fee_enrolment_id', 'fee_head_id', 'fee_concession_type_id', 'method', 'rate', 'amount', 'from_month']);

            $table->noOverlappingDates('from_month', 'to_month', ['fee_enrolment_id', 'fee_head_id', 'fee_concession_type_id'], where: "status in ('submitted', 'approved', 'ended')");
            $table->checkConstraint('rate_or_amount', "(method = 'percent' and rate is not null and amount is null) or (method = 'fixed_per_month' and amount is not null and rate is null)");
            $table->checkConstraint('rate_range', 'rate is null or rate between 0 and 1');
            $table->checkConstraint('from_first_of_month', 'extract(day from from_month) = 1');
            $table->checkConstraint('to_first_of_month', 'to_month is null or extract(day from to_month) = 1');
            $table->checkConstraint('months_in_order', 'to_month is null or from_month <= to_month');
            // Submitted with its maker; approved (and ended) and rejected exactly as decided; an ended one has its end.
            $table->checkConstraint('submitted_by_maker', "(status = 'draft') = (submitted_by_user_id is null) and (submitted_by_user_id is null) = (submitted_at is null)");
            $table->checkConstraint('status_as_decided', "(status in ('approved', 'ended')) = (decision is not distinct from 'approved') and (status = 'rejected') = (decision is not distinct from 'rejected')");
            $table->checkConstraint('ended_has_end', "status <> 'ended' or to_month is not null");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_concessions');
    }
};

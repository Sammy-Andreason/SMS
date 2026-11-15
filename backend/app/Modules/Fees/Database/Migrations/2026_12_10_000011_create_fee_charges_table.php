<?php

declare(strict_types=1);

use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Queries\Schema\ChargeTriggers;
use App\Platform\Database\Triggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a student is charged (design 3.6; Fact, insert-only): a head, for an enrolment, from a source, with the
     * months it covers (the first of the first to the last day of the last; both or neither), how many it charges (a
     * plan charge; a once charge has none, C5a ruling I3), the calendar row and schedule line it was priced from, its
     * unit and whole amounts, and the days it is issued and due. Never changed or removed: a cancellation or a
     * write-off is an adjustment (C10a), and the charge's months stay charged.
     *
     * The backstops of "a month is charged once": no two schedule charges of one enrolment and head (plan and once a
     * year) overlap in their months; one schedule admission charge per student and head; one module charge per
     * origin. A charge's student is its enrolment's (ChargeTriggers). And a calendar row a charge points at never
     * changes (ChargeTriggers, on fee_plan_instalments).
     */
    public function up(): void
    {
        Schema::create('fee_charges', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->tenantForeign('enrolment_id', 'enrolments');
            $table->tenantForeign('fee_head_id', 'fee_heads');
            $table->enum_check('source', ChargeSource::class);
            $table->enum_check('basis', FeeBasis::class);
            $table->date('covers_from')->nullable();
            $table->date('covers_to')->nullable();
            $table->integer('months')->nullable();
            $table->tenantForeign('fee_plan_instalment_id', 'fee_plan_instalments', nullable: true);
            $table->tenantForeign('fee_schedule_line_id', 'fee_schedule_lines', nullable: true);
            $table->money('unit_amount', positive: true)->nullable();
            $table->money('amount', positive: true);
            $table->date('issued_on');
            $table->date('due_on');
            $table->text('description');
            $table->text('origin_type')->nullable();
            $table->uuid('origin_id')->nullable();

            $table->index(['school_id', 'enrolment_id', 'due_on']);
            $table->noOverlappingDates('covers_from', 'covers_to', ['enrolment_id', 'fee_head_id'], where: "source = 'schedule' and basis in ('plan', 'once_per_year')");
            $table->uniqueWhere('fee_charges_admission_once', ['school_id', 'student_id', 'fee_head_id'], "source = 'schedule' and basis = 'once_on_admission'");
            $table->uniqueWhere('fee_charges_module_origin_once', ['school_id', 'origin_type', 'origin_id'], "source = 'module'");

            // A charge with months covers them; with none, it covers nothing. (ExpectedCharges reads a cover with no
            // end as open-ended, so half of one is refused.)
            $table->checkConstraint('covers_both_or_neither', '(covers_from is null) = (covers_to is null)');
            $table->checkConstraint('covers_in_order', 'covers_from is null or covers_from <= covers_to');
            $table->checkConstraint('covers_from_first_of_month', 'covers_from is null or extract(day from covers_from) = 1');
            $table->checkConstraint('covers_to_last_of_month', 'covers_to is null or extract(day from covers_to + 1) = 1');
            // A generated charge always covers its months: the no-overlap rule above compares them, and a null range
            // would be unbounded.
            $table->checkConstraint('schedule_covers', "source <> 'schedule' or covers_from is not null");
            $table->checkConstraint('months_positive', 'months is null or months >= 1');
            // A once charge is the head's whole price, with no months (D21, C5a ruling I3); a generated plan charge
            // counts its months.
            $table->checkConstraint('once_without_months', "basis not in ('once_per_year', 'once_on_admission') or months is null");
            $table->checkConstraint('schedule_plan_months', "source <> 'schedule' or basis <> 'plan' or months is not null");
            $table->checkConstraint('issued_not_after_due', 'issued_on <= due_on');
            $table->checkConstraint('origin_both_or_neither', '(origin_type is null) = (origin_id is null)');
            $table->checkConstraint('module_has_origin', "(source = 'module') = (origin_type is not null)");

            $table->insertOnly();
        });

        ChargeTriggers::createStudentMatchesCheck();
        ChargeTriggers::createInstalmentUsedCheck();
    }

    public function down(): void
    {
        Triggers::drop('fee_plan_instalments', ChargeTriggers::INSTALMENT_USED);
        Schema::dropIfExists('fee_charges');
    }
};

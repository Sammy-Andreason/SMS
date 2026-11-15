<?php

declare(strict_types=1);

use App\Modules\Fees\PeriodKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The fee side of an enrolment (design 3.5; Master): one per People enrolment, made lazily by
     * EnsureFeeEnrolment. Its billing period is whole months, billing_from the first of the first month and
     * billing_to the last day of the last (as a calendar row's covers_from and covers_to); period_kind names what was
     * agreed (D7; not_billed: kept for locking and opening arrears, nothing generated, R5). confirmed_by_user_id is
     * the last person who set any of it; null while the enrolment is still on the defaults. Every money Action locks
     * this row FOR UPDATE (design 5.5, step 4), so it keeps UPDATE.
     */
    public function up(): void
    {
        Schema::create('fee_enrolments', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('enrolment_id', 'enrolments');
            $table->date('billing_from');
            $table->date('billing_to');
            $table->enum_check('period_kind', PeriodKind::class);
            $table->foreignUuid('confirmed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('note')->nullable();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('confirmed_by_user_id');

            $table->unique(['school_id', 'enrolment_id']);
            $table->checkConstraint('billing_from_first_of_month', 'extract(day from billing_from) = 1');
            $table->checkConstraint('billing_to_last_of_month', 'extract(day from billing_to + 1) = 1');
            $table->checkConstraint('billing_in_order', 'billing_from <= billing_to');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_enrolments');
    }
};

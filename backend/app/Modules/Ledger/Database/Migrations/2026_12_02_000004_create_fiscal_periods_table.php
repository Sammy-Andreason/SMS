<?php

declare(strict_types=1);

use App\Modules\Ledger\PeriodStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The months of a financial year (design 3.11, 3.12), one row per month, never overlapping. status is the only
     * stored state: a closed month carries who closed it and when; reopening clears both (the history is in
     * ledger_period_events). A period's year and dates never move once written.
     */
    public function up(): void
    {
        Schema::create('fiscal_periods', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fiscal_year_id', 'fiscal_years');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->enum_check('status', PeriodStatus::class)->default(PeriodStatus::Open->value);
            $table->timestampTz('closed_at')->nullable();
            $table->foreignUuid('closed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('closed_by_user_id');

            $table->noOverlappingDates('starts_on', 'ends_on');
            $table->checkConstraint('ends_after_start', 'ends_on >= starts_on');
            $table->checkConstraint('closed_complete', "(status = 'closed') = (closed_at is not null) and (closed_at is null) = (closed_by_user_id is null)");
        });

        Schema::table('fiscal_periods', function (Blueprint $table) {
            $table->immutableColumns(['fiscal_year_id', 'starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_periods');
    }
};

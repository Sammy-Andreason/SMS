<?php

declare(strict_types=1);

use App\Modules\Ledger\PeriodAction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every close and reopen of a month, as it happened (design 3.11; Fact, insert-only). ledger:verify reads it to
     * tell whether a journal went into a month that was closed when it was posted. A reopen carries its reason.
     */
    public function up(): void
    {
        Schema::create('ledger_period_events', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fiscal_period_id', 'fiscal_periods');
            $table->enum_check('action', PeriodAction::class);
            $table->text('reason')->nullable();
            $table->foreignUuid('by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('at');
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('by_user_id');

            $table->checkConstraint('reopen_has_reason', "action <> 'reopened' or nullif(btrim(reason), '') is not null");
        });

        Schema::table('ledger_period_events', function (Blueprint $table) {
            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_period_events');
    }
};

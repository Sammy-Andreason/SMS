<?php

declare(strict_types=1);

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Queries\Schema\SettlementTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What reduces a charge (design 3.6; Fact, insert-only): a concession written with the charge it reduces (C6),
     * a cancellation or a write-off (C10a), of a positive amount, effective on a day, with its reason and who made
     * it. Never changed or removed: one is undone by a reversing row (`reverses_adjustment_id`), at most once. No
     * approval columns (plan N3): a write-off or cancellation waiting for approval is a request (C10a adds the
     * table, and the foreign key of `fee_adjustment_request_id`). A concession is applied to a charge once.
     *
     * A charge is never settled beyond its amount: the adjustments in force (not reversals, and not reversed) add up
     * to no more than it (SettlementTriggers, which C7a extends to allocations).
     */
    public function up(): void
    {
        Schema::create('fee_charge_adjustments', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_charge_id', 'fee_charges');
            $table->enum_check('kind', AdjustmentKind::class);
            $table->money('amount', positive: true);
            $table->date('effective_on');
            $table->text('reason');
            $table->tenantForeign('fee_concession_id', 'fee_concessions', nullable: true);
            $table->uuid('fee_adjustment_request_id')->nullable();
            $table->tenantForeign('reverses_adjustment_id', 'fee_charge_adjustments', nullable: true);
            $table->foreignUuid('by_user_id')->constrained('users')->restrictOnDelete();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('by_user_id');

            $table->unique(['school_id', 'reverses_adjustment_id']);
            $table->uniqueWhere('fee_charge_adjustments_concession_once', ['school_id', 'fee_charge_id', 'fee_concession_id'], 'reverses_adjustment_id is null and fee_concession_id is not null');
            $table->checkConstraint('concession_names_its_concession', "(kind = 'concession') = (fee_concession_id is not null)");
            $table->checkConstraint('reverses_another', 'reverses_adjustment_id is distinct from id');

            $table->insertOnly();
        });

        SettlementTriggers::createAdjustmentCheck();
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_charge_adjustments');
    }
};

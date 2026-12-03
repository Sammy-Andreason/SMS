<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\Schema\SettlementTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which charges a payment line's money settled (design 3.6; Fact, insert-only): an amount of one line to one
     * charge of the same student, on a day, at receipt (RecordPayment) or later from advance (C7b), by whom. Never
     * changed or removed: one is undone, once and whole, by a row that releases it (C9). In force while it releases
     * nothing and nothing releases it.
     *
     * The backstops (SettlementTriggers): a charge is never settled beyond its amount, now its adjustments and its
     * allocations in force together (the adjustments' trigger is installed again with the allocations in its sum);
     * and a line is never used beyond its amount (allocations in force; refunds join in C10b).
     */
    public function up(): void
    {
        Schema::create('fee_allocations', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('fee_payment_line_id', 'fee_payment_lines');
            $table->tenantForeign('fee_charge_id', 'fee_charges');
            $table->money('amount', positive: true);
            $table->date('allocated_on');
            $table->boolean('at_receipt');
            $table->tenantForeign('releases_allocation_id', 'fee_allocations', nullable: true);
            $table->foreignUuid('by_user_id')->constrained('users')->restrictOnDelete();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('by_user_id');

            $table->unique(['school_id', 'releases_allocation_id']);
            $table->checkConstraint('releases_another', 'releases_allocation_id is distinct from id');
            $table->matchingParents('student_matches', 'fee_payment_line_id', 'fee_payment_lines', 'fee_charge_id', 'fee_charges', ['student_id']);

            $table->insertOnly();
        });

        SettlementTriggers::createAdjustmentCheck();
        SettlementTriggers::createAllocationChecks();
    }

    public function down(): void
    {
        SettlementTriggers::createAdjustmentCheck(withAllocations: false);
        Schema::dropIfExists('fee_allocations');
    }
};

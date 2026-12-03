<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C12 (C11 M6; 000022 to 000025 have run and are not edited): a student re-admitted before being settled has the
     * months away cancelled (a middle range: from the month after the one they left in to the month before the one
     * they came back in). Most such cancellations wait for the principal, so the request keeps the mark's last month
     * too (`leaving_to`, as `fee_charge_adjustments` does since 000023), and the approval copies it onto the
     * adjustment: the re-admitted list then never offers those months for re-issue. A first of month, only with
     * `leaving_from`, and not before it. A decided request is frozen whole (freezeRows), so the mark is fixed with it.
     */
    public function up(): void
    {
        Schema::table('fee_adjustment_requests', function (Blueprint $table) {
            $table->date('leaving_to')->nullable();
            $table->checkConstraint('leaving_to_first_of_month', 'leaving_to is null or extract(day from leaving_to) = 1');
            $table->checkConstraint('leaving_range', 'leaving_to is null or (leaving_from is not null and leaving_to >= leaving_from)');
        });
    }

    public function down(): void
    {
        Schema::table('fee_adjustment_requests', function (Blueprint $table) {
            $table->dropCheckConstraint('leaving_range');
            $table->dropCheckConstraint('leaving_to_first_of_month');
            $table->dropColumn('leaving_to');
        });
    }
};

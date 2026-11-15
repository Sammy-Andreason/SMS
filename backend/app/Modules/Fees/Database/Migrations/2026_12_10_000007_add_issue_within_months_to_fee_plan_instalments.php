<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An instalment is issued no later than the last day of the months it covers (ruling M2, C3 review): it may be
     * billed ahead, never after its months are over. SaveInstalment refuses it first.
     */
    public function up(): void
    {
        Schema::table('fee_plan_instalments', function (Blueprint $table) {
            $table->checkConstraint('issue_within_months', 'issue_on <= covers_to');
        });
    }

    public function down(): void
    {
        Schema::table('fee_plan_instalments', function (Blueprint $table) {
            $table->dropCheckConstraint('issue_within_months');
        });
    }
};

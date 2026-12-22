<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A leaving day recorded in advance (the accountant, 2026-12-21): `leaving_on` holds the day while it has not
     * come yet. The enrolment stays active with no `left_on` until the day has passed, then SettleLeavingDays closes
     * it as left on that day and clears this column. Only an active enrolment's `leaving_on` means anything. Never
     * before the joining day, as `left_on`.
     */
    public function up(): void
    {
        Schema::table('enrolments', function (Blueprint $table) {
            $table->date('leaving_on')->nullable();
            $table->checkConstraint('leaving_on_check', 'leaving_on is null or leaving_on >= joined_on');
            $table->index(['school_id', 'leaving_on']);
        });
    }

    public function down(): void
    {
        Schema::table('enrolments', function (Blueprint $table) {
            $table->dropIndex(['school_id', 'leaving_on']);
            $table->dropCheckConstraint('leaving_on_check');
            $table->dropColumn('leaving_on');
        });
    }
};

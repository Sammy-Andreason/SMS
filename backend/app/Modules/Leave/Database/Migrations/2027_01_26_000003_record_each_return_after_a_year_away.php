<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Owner decision D30, review N1: each leave year that someone restored a year or more after they were archived came
     * back from, for each leave type (Leave\Listeners\LapseLeaveOnReturn). That year carries nothing when it closes,
     * not even days given back after the return, and whether anything lapsed at the return or not (a ledger line is
     * never 0 days, so the lapse line alone cannot mark a year where nothing was free). Fact, insert-only; once per
     * staff member, type and year. Written by LeaveLedgerWriter only, under the staff row lock.
     */
    public function up(): void
    {
        Schema::create('leave_returns', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantForeign('leave_type_id', 'leave_types');
            $table->smallInteger('leave_year');
            $table->timestampTz('archived_at');

            $table->unique(['school_id', 'staff_id', 'leave_type_id', 'leave_year'], 'leave_returns_once_unique');

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_returns');
    }
};

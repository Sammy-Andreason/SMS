<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Owner decision D27: for the first 30 days of a new leave year the office may record days against the year just
     * closed, and that year's close is counted again as if the days had been there (AdjustLeaveBalance). The recount
     * is written as lines tied to the opening that closed the year, each with the office's note: a carry forward in
     * both years (either sign) and a lapse in the closed year, positive when days that lapsed are used after all.
     *
     * - `leave_ledger_opening_once` keeps an opening's own lines (no note) once of each kind in each year; its
     *   recount lines carry a note and may be many.
     * - `lapse`: a positive lapse is a recount only (tied to an opening, with a note).
     * - `recount`: a line tied to an opening carries a note only when it is a recount, of a carry or a lapse.
     */
    public function up(): void
    {
        Schema::table('leave_ledger', function (Blueprint $table) {
            $table->dropIndex('leave_ledger_opening_once');
            $table->uniqueWhere('leave_ledger_opening_once', ['school_id', 'opening_id', 'kind', 'leave_year'], 'opening_id is not null and note is null');
            $table->dropCheckConstraint('lapse');
            $table->checkConstraint('lapse', "kind <> 'lapse' or ((opening_id is null) <> (leave_request_id is null) and (days < 0 or (opening_id is not null and note is not null)))");
            $table->checkConstraint('recount', "opening_id is null or note is null or kind in ('carry_forward', 'lapse')");
        });
    }

    /**
     * Forward only once used (review M4): the old constraints refuse the lines this one allows, so down() fails while
     * any such line is in the ledger, which is insert-only.
     */
    public function down(): void
    {
        Schema::table('leave_ledger', function (Blueprint $table) {
            $table->dropCheckConstraint('recount');
            $table->dropCheckConstraint('lapse');
            $table->checkConstraint('lapse', "kind <> 'lapse' or (days < 0 and (opening_id is null) <> (leave_request_id is null))");
            $table->dropIndex('leave_ledger_opening_once');
            $table->uniqueWhere('leave_ledger_opening_once', ['school_id', 'opening_id', 'kind', 'leave_year'], 'opening_id is not null');
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A bank adjustment's two dates (F1 fix round 1, ruling: charges and interest turn up at reconciliation, after the
     * month closed): `adjusted_on`, the day the bank's statement shows, which the accountant types, and `entry_date`,
     * the day the books see it (that day while its month is open; today when it is closed and the accountant asked to
     * post on today's date, design 5.4), as a transfer's `transferred_on` and `entry_date`.
     *
     * Not backfilled from `entry_date`: an UPDATE by the migration's role, with no school set, reaches no row under the
     * table's forced row-level security (as the journal drafts' editors migration notes), and the freeze trigger holds
     * every column of a recorded row. The column is NOT NULL with no default, so on a table that already holds
     * adjustments this migration stops rather than leave one without its date; when it was written no school had
     * recorded one (Banking was on nowhere).
     */
    public function up(): void
    {
        Schema::table('bank_adjustments', function (Blueprint $table) {
            $table->date('adjusted_on');
            $table->checkConstraint('entry_not_before_adjusted', 'entry_date >= adjusted_on');
        });
    }

    public function down(): void
    {
        Schema::table('bank_adjustments', function (Blueprint $table) {
            $table->dropCheckConstraint('entry_not_before_adjusted');
            $table->dropColumn('adjusted_on');
        });
    }
};

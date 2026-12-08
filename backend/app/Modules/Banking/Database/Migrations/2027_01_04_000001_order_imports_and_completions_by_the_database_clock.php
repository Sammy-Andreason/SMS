<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a statement was imported and a reconciliation completed, to the microsecond by the database's own clock
     * (Phase F re-review I-A, the same second): `written_at` on `bank_statements` and `bank_reconciliations`, set by
     * the database when the row is written (`clock_timestamp()`, the time of the insert itself, not of its
     * transaction's start). Both are written under the bank's details row, so the later write's time is after the
     * earlier one committed, and MatchReads::anyImportedSince() tells them apart even within one second. Null on the
     * rows written before this column (their order falls back to `imported_at` and `completed_at`, to the second): the
     * column is added with no default, so they are not all given the moment of this migration, and the default is set
     * after. No row changes.
     */
    public function up(): void
    {
        foreach (['bank_statements', 'bank_reconciliations'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->timestampTz('written_at', 6)->nullable();
            });
            Schema::table($name, function (Blueprint $table) {
                $table->timestampTz('written_at', 6)->nullable()->default(new Expression('clock_timestamp()'))->change();
            });
        }
    }

    public function down(): void
    {
        foreach (['bank_statements', 'bank_reconciliations'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('written_at');
            });
        }
    }
};

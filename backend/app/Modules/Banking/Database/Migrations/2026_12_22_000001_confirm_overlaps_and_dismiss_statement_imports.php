<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Statement imports waiting for their job (F2 fix round 1):
     * - `overlap_confirmed`: the accountant ticked "these are new lines, import them" for lines dated inside a period
     *   an earlier statement already covers (review I2); the job refuses such lines without it.
     * - `dismissed_at`: a refused import the person who imported it has cleared from the statements list (review M10).
     *   The row stays (Draft), as does its stored file.
     */
    public function up(): void
    {
        Schema::table('bank_statement_imports', function (Blueprint $table) {
            $table->boolean('overlap_confirmed')->default(false);
            $table->timestampTz('dismissed_at')->nullable();
            $table->checkConstraint('dismissed_when_failed', "dismissed_at is null or status = 'failed'");
        });
    }

    public function down(): void
    {
        Schema::table('bank_statement_imports', function (Blueprint $table) {
            $table->dropCheckConstraint('dismissed_when_failed');
            $table->dropColumn(['overlap_confirmed', 'dismissed_at']);
        });
    }
};

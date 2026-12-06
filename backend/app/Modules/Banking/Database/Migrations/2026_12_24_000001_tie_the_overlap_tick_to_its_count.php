<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The import form's tick on a statement waiting for its job is tied to what the preview showed (F2 fix round 2):
     * `overlap_confirmed_count`, how many new lines dated inside a period already imported it confirmed (the file is
     * the import's own, `file_sha256`). The job refuses when it finds another count. Set with the tick, or neither.
     */
    public function up(): void
    {
        Schema::table('bank_statement_imports', function (Blueprint $table) {
            $table->integer('overlap_confirmed_count')->nullable();
            $table->checkConstraint('overlap_count_with_tick', '(overlap_confirmed_count is null) = (not overlap_confirmed) and (overlap_confirmed_count is null or overlap_confirmed_count > 0)');
        });
    }

    public function down(): void
    {
        Schema::table('bank_statement_imports', function (Blueprint $table) {
            $table->dropCheckConstraint('overlap_count_with_tick');
            $table->dropColumn('overlap_confirmed_count');
        });
    }
};

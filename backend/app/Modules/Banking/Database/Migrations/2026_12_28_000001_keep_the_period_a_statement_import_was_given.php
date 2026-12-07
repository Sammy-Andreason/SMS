<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A statement waiting for its job keeps the period the accountant confirmed on the import form (Phase F review
     * I-1): `period_from` and `period_to`, the lines' own first and last dates unless an end was moved. The job checks
     * them against the lines again. Null on a row queued before this column (its job takes the lines' dates). No row
     * changes.
     */
    public function up(): void
    {
        Schema::table('bank_statement_imports', function (Blueprint $table) {
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->checkConstraint('period_together', '(period_from is null) = (period_to is null) and (period_from is null or period_from <= period_to)');
        });
    }

    public function down(): void
    {
        Schema::table('bank_statement_imports', function (Blueprint $table) {
            $table->dropCheckConstraint('period_together');
            $table->dropColumn(['period_from', 'period_to']);
        });
    }
};

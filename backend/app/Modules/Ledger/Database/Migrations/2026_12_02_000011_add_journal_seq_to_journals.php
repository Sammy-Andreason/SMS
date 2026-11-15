<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The number the journal counter handed out for a journal (B5 review, I3): journal_no is that number formatted
     * by a pattern the school may change, so ledger:verify checks the gaps on this. Unique per financial year, from
     * 1. NOT NULL: no school has a posted journal yet.
     */
    public function up(): void
    {
        Schema::table('journals', function (Blueprint $table) {
            $table->integer('journal_seq');
            $table->unique(['school_id', 'fiscal_year_id', 'journal_seq']);
            $table->checkConstraint('journal_seq_positive', 'journal_seq >= 1');
        });
    }

    public function down(): void
    {
        Schema::table('journals', function (Blueprint $table) {
            $table->dropColumn('journal_seq');
        });
    }
};

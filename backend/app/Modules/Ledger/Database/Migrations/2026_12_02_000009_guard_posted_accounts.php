<?php

declare(strict_types=1);

use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An account keeps what its posted lines were posted under (ledger_accounts_posted). And three indexes
     * tenantForeign made that a unique index already leads with: its foreign key is served by the unique one.
     */
    public function up(): void
    {
        JournalTriggers::createPostedAccountGuard();

        Schema::table('journals', function (Blueprint $table) {
            $table->dropIndex('journals_school_id_reverses_journal_id_index');   // unique (school_id, reverses_journal_id)
            $table->dropIndex('journals_school_id_fiscal_year_id_index');        // unique (school_id, fiscal_year_id, journal_no)
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropIndex('journal_lines_school_id_journal_id_index');       // unique (school_id, journal_id, line_no)
        });
    }

    public function down(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->index(['school_id', 'journal_id']);
        });

        Schema::table('journals', function (Blueprint $table) {
            $table->index(['school_id', 'fiscal_year_id']);
            $table->index(['school_id', 'reverses_journal_id']);
        });

        JournalTriggers::dropPostedAccountGuard();
    }
};

<?php

declare(strict_types=1);

use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Posted journals (ARCHITECTURE 4.1; Fact, insert-only): a row here is posted and final, with no status. One
     * journal per source event; a journal is reversed at most once, by a reversal that names it; numbers are unique
     * per financial year. The journals_period trigger keeps a journal inside its period, of its year, and out of a
     * closed month.
     */
    public function up(): void
    {
        Schema::create('journals', function (Blueprint $table) {
            $table->tenant();
            $table->text('journal_no');
            $table->date('entry_date');
            $table->tenantForeign('fiscal_year_id', 'fiscal_years');
            $table->tenantForeign('fiscal_period_id', 'fiscal_periods');
            $table->enum_check('kind', JournalKind::class);
            $table->text('description');
            $table->text('source_type');
            $table->uuid('source_id');
            $table->text('source_event');
            $table->tenantForeign('reverses_journal_id', 'journals', nullable: true);
            $table->money('total_amount', positive: true);
            $table->timestampTz('posted_at');
            $table->foreignUuid('posted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('payload_hash');
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('posted_by_user_id');

            $table->unique(['school_id', 'source_type', 'source_id', 'source_event']);
            $table->unique(['school_id', 'reverses_journal_id']);
            $table->unique(['school_id', 'fiscal_year_id', 'journal_no']);
            $table->index(['school_id', 'entry_date']);
            $table->checkConstraint('reversal_reverses', "(kind = 'reversal') = (reverses_journal_id is not null) and reverses_journal_id is distinct from id");
        });

        Schema::table('journals', function (Blueprint $table) {
            $table->insertOnly();
        });

        JournalTriggers::createPeriodCheck();
    }

    public function down(): void
    {
        Schema::dropIfExists('journals');
    }
};

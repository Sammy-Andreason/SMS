<?php

declare(strict_types=1);

use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Phase B review's database guards (I4, M3, M4). The lines trigger now also refuses a line on accumulated
     * surplus outside an opening journal or the reversal of one, for any writer; the posted-account guard keeps an
     * account's system key once it has lines; a mapping keeps its key and account once that account has lines; and a
     * financial year's name, the scope its journals are numbered in, never changes. Each trigger is `create or
     * replace`, so a database migrated before matches a fresh one.
     */
    public function up(): void
    {
        JournalTriggers::createAccountCheck();
        JournalTriggers::createPostedAccountGuard();
        JournalTriggers::createPostedMappingGuard();

        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->dropImmutableColumns();
            $table->immutableColumns(['name', 'starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        JournalTriggers::dropPostedMappingGuard();

        Schema::table('fiscal_years', function (Blueprint $table) {
            $table->dropImmutableColumns();
            $table->immutableColumns(['starts_on', 'ends_on']);
        });
    }
};

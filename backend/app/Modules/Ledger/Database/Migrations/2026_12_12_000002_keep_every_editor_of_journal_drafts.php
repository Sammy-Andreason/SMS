<?php

declare(strict_types=1);

use App\Modules\Ledger\Queries\Schema\DraftTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every user who ever saved a manual journal draft (L3 re-review I1b): `updated_by_user_id` keeps only the last,
     * so an earlier editor who wrote its control lines dropped out of its makers when someone saved after them.
     * `editor_user_ids` (a JSON list of user ids) only grows, and is fixed once the draft is submitted
     * (DraftTriggers::createEditorsGuard()). Drafts written before it keep an empty list: no backfill runs here (an
     * UPDATE by the migration's role, with no school set, reaches no row under the table's forced row-level security,
     * which is what the one this migration first carried did). JournalDraft::makers() counts their author and last
     * editor from their own columns, and SaveJournalDraft carries both into the list at the next save.
     */
    public function up(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->jsonb('editor_user_ids')->default('[]');
        });

        DraftTriggers::createEditorsGuard();
    }

    public function down(): void
    {
        DraftTriggers::dropEditorsGuard();
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->dropColumn('editor_user_ids');
        });
    }
};

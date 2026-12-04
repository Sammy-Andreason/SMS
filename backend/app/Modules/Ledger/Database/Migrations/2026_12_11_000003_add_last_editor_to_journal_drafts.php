<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who last wrote a manual journal draft (L3 re-review I1): any holder of ledger.journal.post may rewrite another's
     * draft, so its last editor counts as its maker for the approval too, with its author and its submitter. Set by
     * every save (nullable only for a draft written before this column).
     */
    public function up(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->foreignUuid('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('updated_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('updated_by_user_id');
        });
    }
};

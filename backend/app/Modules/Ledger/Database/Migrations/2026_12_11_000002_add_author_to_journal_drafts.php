<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who wrote a manual journal draft (L3 review m2): its author counts as its maker for the approval, as its
     * submitter does, so neither decides it. Set by SaveJournalDraft and CopyJournalDraft on a new draft, never
     * changed after (nullable only for a draft written before this column).
     */
    public function up(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('created_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by_user_id');
        });
    }
};

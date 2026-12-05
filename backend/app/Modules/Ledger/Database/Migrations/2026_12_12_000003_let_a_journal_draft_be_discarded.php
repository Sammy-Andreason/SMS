<?php

declare(strict_types=1);

use App\Modules\Ledger\JournalDraftStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A manual journal draft nobody will post is discarded (phase L review I2b; DiscardJournalDraft), so it never
     * blocks a month's close or waits in the principal's list again:
     *  - status takes 'discarded' (the CHECK is rebuilt from the enum as it is now);
     *  - `status_as_decided` gains its branch: a discarded draft was a draft (undecided, never submitted), waiting
     *    (undecided, with its submitter) or approved; the other branches are as they were;
     *  - the freeze covers it: a discarded draft never changes again, as a rejected or a posted one.
     * Who discarded it and why are on its audit event (`ledger.journal_draft.discarded`, with the reason).
     */
    public function up(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->replaceEnumCheck('status', JournalDraftStatus::class);
            $table->dropCheckConstraint('status_as_decided');
            $table->checkConstraint('status_as_decided', "case status
                when 'draft' then decision is null and submitted_by_user_id is null
                when 'submitted' then decision is null and submitted_by_user_id is not null
                when 'approved' then decision is not distinct from 'approved'
                when 'rejected' then decision is not distinct from 'rejected'
                when 'discarded' then decision is null or decision is not distinct from 'approved'
                else (decision is null and submitted_by_user_id is null) or decision is not distinct from 'approved' end");
            $table->freezeRows(when: "old.status in ('rejected', 'posted', 'discarded')");
        });
    }

    /**
     * Only while no draft is discarded: the old rules cannot hold one. The status CHECK keeps 'discarded', which the
     * enum still has (it is built from the enum).
     */
    public function down(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->dropCheckConstraint('status_as_decided');
            $table->checkConstraint('status_as_decided', "case status
                when 'draft' then decision is null and submitted_by_user_id is null
                when 'submitted' then decision is null and submitted_by_user_id is not null
                when 'approved' then decision is not distinct from 'approved'
                when 'rejected' then decision is not distinct from 'rejected'
                else (decision is null and submitted_by_user_id is null) or decision is not distinct from 'approved' end");
            $table->freezeRows(when: "old.status in ('rejected', 'posted')");
        });
    }
};

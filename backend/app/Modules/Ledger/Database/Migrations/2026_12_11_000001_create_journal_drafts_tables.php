<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Queries\Schema\DraftTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Manual journals being prepared (design 3.11, 4.1; D42; plan L3, M8; Master, approvable). A draft is the
     * accountant's work in progress: its date, description and lines change freely while it is a `draft`
     * (SaveJournalDraft). It posts as one journal of kind manual (PostManualJournal, P18); while the school wants it,
     * and always when a line is on a control account (receivable, advance, payable; ruling R1), only after the
     * principal's approval (submitted, then approved or rejected by a holder of ledger.control.override, never by its
     * author, last editor or submitter: later migrations add the first two). `total_amount` is the larger of its two
     * sides, so an unbalanced draft has one too. `override_reason` is the maker's reason for a control line, which the
     * principal reads; their approval is the override.
     *
     * Each status is held by a CHECK: a draft is neither submitted nor decided; a submitted one waits; an approved or
     * rejected one is decided so; a posted one carries who posted it and when, and was approved or never submitted.
     * A rejected or posted draft never changes again (the freeze trigger, with no exit); what the decision covers (the
     * date and the amount) never changes once decided (approvable). Lines (journal_draft_lines; Draft) are rewritten
     * while the draft is a draft only (DraftTriggers): one side each, a party with its kind or none.
     */
    public function up(): void
    {
        Schema::create('journal_drafts', function (Blueprint $table) {
            $table->tenant();
            $table->date('entry_date');
            $table->text('description');
            $table->money('total_amount');
            $table->enum_check('status', JournalDraftStatus::class);
            $table->text('override_reason')->nullable();
            $table->foreignUuid('posted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at')->nullable();
            $table->approvable(decides: ['entry_date', 'total_amount']);
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('posted_by_user_id');
            $table->index(['school_id', 'status']);

            $table->checkConstraint('submitted_complete', '(submitted_by_user_id is null) = (submitted_at is null)');
            $table->checkConstraint('status_as_decided', "case status
                when 'draft' then decision is null and submitted_by_user_id is null
                when 'submitted' then decision is null and submitted_by_user_id is not null
                when 'approved' then decision is not distinct from 'approved'
                when 'rejected' then decision is not distinct from 'rejected'
                else (decision is null and submitted_by_user_id is null) or decision is not distinct from 'approved' end");
            $table->checkConstraint('posted_complete', "(posted_at is null) = (posted_by_user_id is null) and (posted_at is not null) = (status = 'posted')");
            $table->checkConstraint('override_reason_text', "override_reason is null or btrim(override_reason) <> ''");

            $table->freezeRows(when: "old.status in ('rejected', 'posted')");
        });

        Schema::create('journal_draft_lines', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('journal_draft_id', 'journal_drafts');
            $table->integer('line_no');
            $table->tenantForeign('account_id', 'ledger_accounts');
            $table->money('debit_amount');
            $table->money('credit_amount');
            $table->enum_check('party_kind', PartyKind::class)->nullable();
            $table->uuid('party_id')->nullable();
            $table->text('memo')->nullable();

            $table->unique(['school_id', 'journal_draft_id', 'line_no']);
            $table->checkConstraint('one_side', '(debit_amount > 0) <> (credit_amount > 0)');
            $table->checkConstraint('party_pair', '(party_kind is null) = (party_id is null)');
        });

        DraftTriggers::createLinesGuard();
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_draft_lines');
        Schema::dropIfExists('journal_drafts');
    }
};

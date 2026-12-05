<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Queries\Schema;

use App\Modules\Ledger\JournalDraftStatus;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;
use Illuminate\Support\Facades\DB;

/**
 * The triggers of the manual journal drafts (plan M8), installed by their migration through Platform\Database\Triggers.
 */
final class DraftTriggers
{
    /** The trigger, and the name its refusal carries. */
    public const string LINES = 'journal_draft_lines_draft';

    /**
     * Before a draft's line is written, changed or removed: its draft (the old row's and the new row's) is still a
     * `draft`. SaveJournalDraft rewrites the lines of a draft only; once it is submitted, decided or posted they stay
     * as they were (the draft row itself is held by its freeze and decision triggers). The draft is read as the writer
     * reads it (under RLS) and held FOR SHARE, so a submit or a post (FOR UPDATE on the draft) and a rewrite cannot
     * cross. A draft it cannot see (another school's) lets the row through to the foreign key and RLS.
     */
    public static function createLinesGuard(): void
    {
        Triggers::install('journal_draft_lines', self::LINES, 'before insert or update or delete', "declare
                draft_status text;
            begin
                if tg_op <> 'INSERT' then
                    ".self::draftCheck('old')."
                end if;
                if tg_op <> 'DELETE' then
                    ".self::draftCheck('new')."
                end if;
                return case when tg_op = 'DELETE' then old else new end;
            end");
    }

    /** The check of one row ($row: `old` or `new`): its draft, if this school's, is still a draft. */
    private static function draftCheck(string $row): string
    {
        $draft = JournalDraftStatus::Draft->value;

        return "select d.status into draft_status from journal_drafts d where d.id = {$row}.journal_draft_id and d.school_id = {$row}.school_id for share;
                    if found and draft_status is distinct from '{$draft}' then
                        ".BlueprintMacros::raiseFor(self::LINES.': a line changes only while its journal draft is a draft', 'check_violation').'
                    end if;';
    }

    /** The guard of a draft's editors, and the name its refusal carries. */
    public const string EDITORS = 'journal_drafts_editors';

    /**
     * Before a draft changes: its editors (`editor_user_ids`, every user who saved it: re-review I1b) only grow, and
     * not at all once it is no longer a draft (submitted, decided or posted), so nobody drops out of its makers.
     */
    public static function createEditorsGuard(): void
    {
        $draft = JournalDraftStatus::Draft->value;

        Triggers::install('journal_drafts', self::EDITORS, 'before update', 'begin
                '.Triggers::checks([[
            "not (new.editor_user_ids @> old.editor_user_ids) or (old.status is distinct from '{$draft}' and new.editor_user_ids is distinct from old.editor_user_ids)",
            self::EDITORS.': a journal draft keeps every editor, and gains none once it is no longer a draft',
        ]]).'
                return new;
            end');
    }

    /** Removes createEditorsGuard()'s trigger (for its migration's down()). */
    public static function dropEditorsGuard(): void
    {
        Triggers::drop('journal_drafts', self::EDITORS);
    }

    /**
     * Fills the editors of the drafts written before they were kept from their author and last editor, as the owner
     * (the migration's connection), past the freeze of a posted or rejected draft: the one change it lets through.
     */
    public static function backfillEditors(): void
    {
        DB::statement('alter table journal_drafts disable trigger journal_drafts_freeze');
        DB::statement("update journal_drafts set editor_user_ids = coalesce((select jsonb_agg(distinct e) from unnest(array[created_by_user_id, updated_by_user_id]) as e where e is not null), '[]'::jsonb)");
        DB::statement('alter table journal_drafts enable trigger journal_drafts_freeze');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries\Schema;

use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;

/**
 * The fee schedule's own trigger (design 3.3: published rows immutable), which only Fees needs, so it lives here and
 * not as a Blueprint macro (plan, Raw SQL). The migrations install it through Platform\Database\Triggers.
 */
final class ScheduleTriggers
{
    /**
     * Before a line or a plan term is inserted, updated or deleted: its version (on an update, the old one and the
     * new one) is still a draft. The version is read as the writer reads it (under RLS) and held FOR SHARE until the
     * write commits. PublishSchedule locks it FOR UPDATE and writes the publisher's own grid before publishing (ruling
     * I1), so a draft save that committed first is overwritten by that grid, never published unseen, and a save
     * that waited for a publish is refused here. A version it cannot see lets the row through to the foreign key and
     * RLS, which refuse it with their own errors. Named `{table}_published`.
     */
    public static function createDraftOnlyCheck(string $table): void
    {
        $name = "{$table}_published";
        $raise = BlueprintMacros::raiseFor("{$name}: the {$table} of a published schedule version never change", 'restrict_violation');
        $check = fn (string $row): string => "select v.status into version_status from fee_schedule_versions v
                    where v.id = {$row}.fee_schedule_version_id and v.school_id = {$row}.school_id for share;
                if version_status = 'published' then
                    {$raise}
                end if;";

        Triggers::install($table, $name, 'before insert or update or delete', "declare
                version_status text;
            begin
                if tg_op in ('UPDATE', 'DELETE') then
                    {$check('old')}
                end if;
                if tg_op = 'DELETE' then
                    return old;
                end if;
                {$check('new')}
                return new;
            end");
    }
}

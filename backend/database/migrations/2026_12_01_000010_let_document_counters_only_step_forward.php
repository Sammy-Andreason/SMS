<?php

declare(strict_types=1);

use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\SchemaInspector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * "Gapless" held by the database, not only by Numbering (Phase A review M2): the app role may no longer delete
     * or truncate a counter, and a trigger named document_counters_step lets next_value change only to
     * old.next_value + 1, for any role (the owner too). The first use inserts the row at 2 and every later use is
     * Numbering::NEXT's `+ 1`, so neither notices. A test's cleanup deletes a counter as the owner, which still may.
     */
    public function up(): void
    {
        DB::statement('revoke delete, truncate on document_counters from '.SchemaInspector::APP_ROLE);
        DB::statement('create or replace function document_counters_step() returns trigger language plpgsql as $body$
            begin
                if new.next_value is distinct from old.next_value and new.next_value is distinct from old.next_value + 1 then
                    '.BlueprintMacros::raiseFor('document_counters_step: a counter only steps forward by one', 'restrict_violation').'
                end if;
                return new;
            end
            $body$');
        DB::statement('create trigger document_counters_step before update on document_counters for each row execute function document_counters_step()');
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists document_counters_step on document_counters');
        DB::statement('drop function if exists document_counters_step()');
        DB::statement('grant delete, truncate on document_counters to '.SchemaInspector::APP_ROLE);
    }
};

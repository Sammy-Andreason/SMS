<?php

declare(strict_types=1);

use App\Platform\Database\BlueprintMacros;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A counter keeps what it counts (Phase A re-review): document_counters_step also refuses any change to
     * counter_key, scope or school_id, for any role, so a counter can never be re-keyed and a fresh row for the old
     * key started again at 1. next_value still only steps forward by one.
     */
    public function up(): void
    {
        DB::statement(self::function(keys: true));
    }

    public function down(): void
    {
        DB::statement(self::function(keys: false));
    }

    private static function function(bool $keys): string
    {
        $keyCheck = $keys ? '
                if new.counter_key is distinct from old.counter_key or new.scope is distinct from old.scope
                    or new.school_id is distinct from old.school_id then
                    '.BlueprintMacros::raiseFor('document_counters_step: a counter keeps its key, scope and school', 'restrict_violation').'
                end if;' : '';

        return 'create or replace function document_counters_step() returns trigger language plpgsql as $body$
            begin'.$keyCheck.'
                if new.next_value is distinct from old.next_value and new.next_value is distinct from old.next_value + 1 then
                    '.BlueprintMacros::raiseFor('document_counters_step: a counter only steps forward by one', 'restrict_violation').'
                end if;
                return new;
            end
            $body$';
    }
};

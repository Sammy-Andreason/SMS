<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Two deferred checks for Platform\Database\ConstraintMode's tests, standing in for a module's (the ledger's balance,
// C7a's payment lines): `fixture_deferred_first` and `fixture_deferred_second`, each refusing a row whose own column is
// below zero, raised under its own name (functions replaced, since migrate:fresh leaves them). No model; rows are written through the query builder in the test.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_deferred_checks', function (Blueprint $table) {
            $table->tenant();
            $table->integer('first')->default(0);
            $table->integer('second')->default(0);
        });

        foreach (['first', 'second'] as $column) {
            DB::unprepared(<<<SQL
                create or replace function fixture_deferred_{$column}() returns trigger language plpgsql as \$\$
                    begin
                        if new.{$column} < 0 then
                            raise exception 'fixture_deferred_{$column}: below zero' using errcode = 'check_violation', constraint = 'fixture_deferred_{$column}';
                        end if;
                        return null;
                    end \$\$;
                create constraint trigger fixture_deferred_{$column} after insert on fixture_deferred_checks
                    deferrable initially deferred for each row execute function fixture_deferred_{$column}();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_deferred_checks');
        DB::unprepared('drop function if exists fixture_deferred_first(); drop function if exists fixture_deferred_second();');
    }
};

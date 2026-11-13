<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// More test-only canaries for the schema conventions suite (final review, findings M8 and ledger 119/121).
// `migrate:fresh` drops the tables and views of the public schema only, so everything else here is created
// re-runnably (drop if exists, create if not exists).
return new class extends Migration
{
    public function up(): void
    {
        // Check 1: school_id present but nullable.
        Schema::create('fixture_bad_nullable_school', function (Blueprint $table) {
            $table->tenant();
        });
        DB::statement('alter table fixture_bad_nullable_school alter column school_id drop not null');

        // Check 1: no unique(school_id, id), so nothing can point a composite foreign key at it.
        Schema::create('fixture_bad_no_unique', function (Blueprint $table) {
            $table->tenant();
        });
        DB::statement('alter table fixture_bad_no_unique drop constraint fixture_bad_no_unique_school_id_id_unique');

        // Check 2: composite and it includes school_id, but paired crosswise: parent_id is matched to the
        // parent's school_id and school_id to its id, so the school is not what the key enforces.
        Schema::create('fixture_bad_swapped_fk', function (Blueprint $table) {
            $table->tenant();
            $table->uuid('parent_id')->nullable();
            $table->foreign(['parent_id', 'school_id'])->references(['school_id', 'id'])->on('fixture_parents')->restrictOnDelete();
            $table->index(['school_id', 'parent_id']);
        });

        // Check 11: deleting the parent would silently delete these rows.
        Schema::create('fixture_bad_cascade_fk', function (Blueprint $table) {
            $table->tenant();
            $table->uuid('parent_id')->nullable();
            $table->foreign(['school_id', 'parent_id'])->references(['school_id', 'id'])->on('fixture_parents')->cascadeOnDelete();
            $table->index(['school_id', 'parent_id']);
        });

        // Database-wide checks. A materialised view carries no row-level security at all.
        DB::statement('drop materialized view if exists fixture_bad_matview');
        DB::statement('create materialized view fixture_bad_matview as select id, school_id from fixture_parents');

        // A table outside the inspected schema.
        DB::statement('create schema if not exists fixture_elsewhere');
        DB::statement('create table if not exists fixture_elsewhere.fixture_stray (id uuid primary key)');

        // A relation owned by sms_definer: it would read every school through the definer_lookup policies.
        DB::unprepared('set role sms_definer; drop view if exists public.fixture_bad_definer_view; reset role');
        DB::statement('create view fixture_bad_definer_view as select id, school_id from fixture_parents');
        DB::statement('alter view fixture_bad_definer_view owner to sms_definer');
    }

    public function down(): void
    {
        DB::unprepared('set role sms_definer; drop view if exists public.fixture_bad_definer_view; reset role');
        DB::statement('drop table if exists fixture_elsewhere.fixture_stray');
        DB::statement('drop schema if exists fixture_elsewhere');
        DB::statement('drop materialized view if exists fixture_bad_matview');

        foreach (['fixture_bad_cascade_fk', 'fixture_bad_swapped_fk', 'fixture_bad_no_unique', 'fixture_bad_nullable_school'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

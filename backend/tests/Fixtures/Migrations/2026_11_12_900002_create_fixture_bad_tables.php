<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Test-only canaries for the schema conventions suite: each table breaks exactly the
// convention its name suggests. The real assertion excludes `fixture_*`; the canary tests
// inspect these tables by name and expect violations.
return new class extends Migration
{
    public function up(): void
    {
        // No RLS, no policy.
        Schema::create('fixture_bad_no_rls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->unique(['school_id', 'id']);
            $table->index('school_id');
            $table->timestampsTz();
        });

        Schema::create('fixture_bad_naive_ts', function (Blueprint $table) {
            $table->tenant();
            $table->timestamp('seen_at')->nullable();
        });

        Schema::create('fixture_bad_float', function (Blueprint $table) {
            $table->tenant();
            $table->float('ratio');
            $table->integer('fee_amount')->default(0);
        });

        // A simple FK into a tenant table: it could point at another school's row.
        Schema::create('fixture_bad_simple_fk', function (Blueprint $table) {
            $table->tenant();
            $table->uuid('parent_id')->nullable();
            $table->foreign('parent_id')->references('id')->on('fixture_parents')->restrictOnDelete();
        });

        // An index that does not lead with school_id.
        Schema::create('fixture_bad_index', function (Blueprint $table) {
            $table->tenant();
            $table->text('code');
            $table->index('code');
        });

        // A (user_id) index with no foreign key behind it: still must lead with school_id.
        Schema::create('fixture_bad_user_index', function (Blueprint $table) {
            $table->tenant();
            $table->uuid('user_id');
            $table->index('user_id');
        });

        // Control: an index leading with a foreign key into a global table passes check 5.
        Schema::create('fixture_global_fk_index', function (Blueprint $table) {
            $table->tenant();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->index('user_id');
        });

        // An index leading with a column of a composite FK into a tenant table: still must lead with school_id.
        Schema::create('fixture_bad_tenant_fk_index', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('parent_id', 'fixture_parents');
            $table->index('parent_id');
        });

        // A composite tenant FK with no supporting index.
        Schema::create('fixture_bad_unindexed_fk', function (Blueprint $table) {
            $table->tenant();
            $table->uuid('parent_id')->nullable();
            $table->foreign(['school_id', 'parent_id'])->references(['school_id', 'id'])->on('fixture_parents')->restrictOnDelete();
        });

        // The enum comment names FixtureStatus, but the CHECK allows an extra value.
        Schema::create('fixture_bad_enum', function (Blueprint $table) {
            $table->tenant();
            $table->text('status');
        });
        DB::statement("alter table fixture_bad_enum add constraint fixture_bad_enum_status_check check (status in ('open', 'closed', 'archived'))");
        DB::statement("comment on column fixture_bad_enum.status is 'enum:Tests\\Fixtures\\Models\\FixtureStatus'");

        // A stand-in log table, and a table pointing a foreign key into it.
        Schema::create('fixture_audit_events', function (Blueprint $table) {
            $table->tenant();
        });
        Schema::create('fixture_notifications', function (Blueprint $table) {
            $table->tenant();
        });
        Schema::create('fixture_attendance_mark_events', function (Blueprint $table) {
            $table->tenant();
        });
        Schema::create('fixture_bad_log_fk', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('event_id', 'fixture_audit_events', nullable: true);
            $table->tenantForeign('notification_id', 'fixture_notifications', nullable: true);
            $table->tenantForeign('mark_event_id', 'fixture_attendance_mark_events', nullable: true);
        });

        Schema::create('fixture_bad_grants', function (Blueprint $table) {
            $table->tenant();
        });
        DB::statement('revoke insert on fixture_bad_grants from sms_app');

        // A non-uuid key.
        Schema::create('fixture_bad_int_id', function (Blueprint $table) {
            $table->id();
            $table->uuid('school_id');
        });

        // definer_lookup, well formed, on a table outside DefinerFunctions::LOOKUP_TABLES.
        Schema::create('fixture_bad_lookup_place', function (Blueprint $table) {
            $table->tenant();
        });
        DefinerFunctions::allowLookup('fixture_bad_lookup_place');

        // definer_lookup in the wrong form.
        Schema::create('fixture_bad_lookup_form', function (Blueprint $table) {
            $table->tenant();
        });
        DB::statement('create policy definer_lookup on fixture_bad_lookup_form for all to public using (true)');

        // A tenant_isolation policy that is weakened: select-only and open to every school.
        Schema::create('fixture_bad_weak_isolation', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->unique(['school_id', 'id']);
            $table->index('school_id');
        });
        DB::statement('alter table fixture_bad_weak_isolation enable row level security');
        DB::statement('alter table fixture_bad_weak_isolation force row level security');
        DB::statement('create policy tenant_isolation on fixture_bad_weak_isolation for select using (true)');

        // Some other policy.
        Schema::create('fixture_bad_policy', function (Blueprint $table) {
            $table->tenant();
        });
        DB::statement('create policy open_read on fixture_bad_policy for select using (true)');
    }

    public function down(): void
    {
        foreach ([
            'fixture_bad_policy', 'fixture_bad_weak_isolation', 'fixture_bad_lookup_form', 'fixture_bad_lookup_place', 'fixture_bad_int_id',
            'fixture_bad_grants', 'fixture_bad_log_fk', 'fixture_attendance_mark_events', 'fixture_notifications', 'fixture_audit_events', 'fixture_bad_enum',
            'fixture_bad_unindexed_fk', 'fixture_bad_tenant_fk_index', 'fixture_global_fk_index', 'fixture_bad_user_index', 'fixture_bad_index', 'fixture_bad_simple_fk', 'fixture_bad_float',
            'fixture_bad_naive_ts', 'fixture_bad_no_rls',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

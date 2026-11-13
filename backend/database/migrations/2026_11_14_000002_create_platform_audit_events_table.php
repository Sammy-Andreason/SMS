<?php

declare(strict_types=1);

use App\Platform\Audit\AuditVia;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Owner (platform) actions: creating a school, a support grant, and so on. Global, no row-level security, so
     * school_id_ref is a plain value (no foreign key; it also survives a school being retired). Insert-only like
     * audit_events.
     */
    public function up(): void
    {
        Schema::create('platform_audit_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('school_id_ref')->nullable();
            $table->timestampTz('occurred_at');
            $table->foreignUuid('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('actor_role')->nullable();
            $table->enum_check('via', AuditVia::class);
            $table->text('request_id')->nullable();
            $table->text('action');
            $table->text('subject_type')->nullable();
            $table->uuid('subject_id')->nullable();
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->text('reason')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->timestampsTz();

            $table->index('occurred_at');
            $table->index('school_id_ref');
            $table->index('actor_user_id');
        });

        DB::statement('revoke update, delete, truncate on platform_audit_events from sms_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_audit_events');
    }
};

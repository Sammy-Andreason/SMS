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
     * The school's audit log (ARCHITECTURE 3.5). Insert-only: the app role may read and add rows, never change or
     * remove them. Nothing points at it with a foreign key (it becomes a partitioned table later, section 9), and
     * subject_type/subject_id reference by value.
     */
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->tenant();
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

            $table->index(['school_id', 'occurred_at']);
            $table->index(['school_id', 'subject_type', 'subject_id']);
            // The FK to the global users table needs an index (check 6); it cannot lead with school_id.
            $table->index('actor_user_id');
        });

        DB::statement('revoke update, delete, truncate on audit_events from sms_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};

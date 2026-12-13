<?php

declare(strict_types=1);

use App\Platform\Identity\SubjectKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The app's inbox (ARCHITECTURE 8.3, 9.2; plan S8, S12): one row per notice and recipient record (a guardian,
     * staff member or student, never a user, so no row tells the school who has a login). Draft and a log table: no
     * foreign key points into it and none leaves it (recipient_id, target_id and student_id name records of several
     * kinds or are pruned with the row), and PruneInbox deletes rows older than 90 days. read_at is set by the inbox
     * API (A8).
     */
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->tenant();
            $table->text('type');
            $table->enum_check('recipient_kind', SubjectKind::class);
            $table->uuid('recipient_id');
            $table->text('title');
            $table->text('body');
            $table->text('target_kind');
            $table->uuid('target_id')->nullable();
            $table->uuid('student_id')->nullable();
            $table->timestampTz('read_at')->nullable();

            // A recipient's inbox, newest first, and its unread count.
            $table->index(['school_id', 'recipient_kind', 'recipient_id', 'created_at']);
            // PruneInbox.
            $table->index(['school_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};

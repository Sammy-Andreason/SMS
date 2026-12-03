<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A parent taken off a student is ended, never deleted (Task 22, ARCHITECTURE 3.4): the link keeps its row with
     * when it ended, who ended it and why (all three, or none: end_complete). The guardian row, shared by siblings
     * (O8), is not touched.
     *
     * An ended link frees its place: "each pair once", "one guardian per slot" and "one primary per student" count
     * only the links that have not ended, so the slot and the primary place can be taken again, by another guardian
     * or by the same one as a new link. The indexes keep their names (LinkGuardian::ROLE_INDEX, ReminderRecipient).
     */
    public function up(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->timestampTz('ended_at')->nullable();
            $table->foreignUuid('ended_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('end_reason')->nullable();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('ended_by_user_id');
            $table->checkConstraint('end_complete', '(ended_at is null) = (ended_by_user_id is null) and (ended_at is null) = (end_reason is null)');

            $table->dropUnique(['school_id', 'guardian_id', 'student_id']);
            $table->uniqueWhere('guardian_students_school_id_guardian_id_student_id_unique', ['school_id', 'guardian_id', 'student_id'], 'ended_at is null');
            $table->dropIndex('guardian_students_school_id_student_id_role_unique');
            $table->uniqueWhere('guardian_students_school_id_student_id_role_unique', ['school_id', 'student_id', 'role'], 'role is not null and ended_at is null');
            $table->dropIndex('guardian_students_school_id_student_id_primary_unique');
            $table->uniqueWhere('guardian_students_school_id_student_id_primary_unique', ['school_id', 'student_id'], 'is_primary and ended_at is null');
        });
    }

    /** Only while no link has ended: the old indexes cannot hold an ended link beside its successor. */
    public function down(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->dropIndex('guardian_students_school_id_student_id_primary_unique');
            $table->uniqueWhere('guardian_students_school_id_student_id_primary_unique', ['school_id', 'student_id'], 'is_primary');
            $table->dropIndex('guardian_students_school_id_student_id_role_unique');
            $table->uniqueWhere('guardian_students_school_id_student_id_role_unique', ['school_id', 'student_id', 'role'], 'role is not null');
            $table->dropIndex('guardian_students_school_id_guardian_id_student_id_unique');
            $table->unique(['school_id', 'guardian_id', 'student_id']);
            $table->dropCheckConstraint('end_complete');
            $table->dropIndex(['ended_by_user_id']);
            $table->dropConstrainedForeignId('ended_by_user_id');
            $table->dropColumn(['ended_at', 'end_reason']);
        });
    }
};

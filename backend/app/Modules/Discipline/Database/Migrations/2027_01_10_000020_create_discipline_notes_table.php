<?php

declare(strict_types=1);

use App\Modules\Discipline\ActionTaken;
use App\Modules\Discipline\Category;
use App\Modules\Discipline\Severity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A discipline note about a student (Master; plan task C1). Never edited after it is saved (S35): only the family's
     * acknowledgement (once, with at most one reply) and a withdrawal (once, with a reason) are added later. Its id may
     * be the phone's.
     */
    public function up(): void
    {
        Schema::create('discipline_notes', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->tenantForeign('author_staff_id', 'staff');
            $table->date('day');
            $table->enum_check('category', Category::class);
            $table->text('what_happened');
            $table->enum_check('action_taken', ActionTaken::class);
            $table->enum_check('severity', Severity::class);
            $table->timestampTz('acknowledged_at')->nullable();
            $table->tenantForeign('acknowledged_by_guardian_id', 'guardians', nullable: true);
            $table->text('parent_reply')->nullable();
            $table->timestampTz('withdrawn_at')->nullable();
            $table->tenantForeign('withdrawn_by_staff_id', 'staff', nullable: true);
            $table->text('withdraw_reason')->nullable();

            $table->checkConstraint('withdrawn_check', '(withdrawn_at is null) = (withdrawn_by_staff_id is null) and (withdrawn_at is null) = (withdraw_reason is null)');
            $table->checkConstraint('acknowledged_check', '(acknowledged_at is null) = (acknowledged_by_guardian_id is null)');
            $table->checkConstraint('reply_check', 'parent_reply is null or (acknowledged_at is not null and char_length(parent_reply) between 1 and 1000)');
            $table->checkConstraint('what_happened_check', 'char_length(what_happened) between 10 and 2000');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discipline_notes');
    }
};

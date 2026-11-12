<?php

declare(strict_types=1);

use App\Platform\Database\DefinerFunctions;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\SubjectKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A login bound to one school record (ARCHITECTURE 3.12). One nullable FK per subject kind instead of a
     * polymorphic subject_id; a CHECK keeps exactly the matching one set. Written only by IdentityBinder.
     */
    public function up(): void
    {
        Schema::create('school_logins', function (Blueprint $table) {
            $table->tenant();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->enum_check('subject_kind', SubjectKind::class);
            $table->tenantForeign('staff_id', 'staff', true);
            $table->tenantForeign('guardian_id', 'guardians', true);
            $table->tenantForeign('student_id', 'students', true);
            $table->enum_check('matched_on', IdentifierType::class);
            $table->timestampTz('bound_at');

            // identity_schools_for_user looks a user up across schools (schema allow-list, check 5).
            $table->index('user_id');
        });

        DB::statement("alter table school_logins add constraint school_logins_one_subject check (
            (subject_kind = 'staff' and staff_id is not null and guardian_id is null and student_id is null)
            or (subject_kind = 'guardian' and guardian_id is not null and staff_id is null and student_id is null)
            or (subject_kind = 'student' and student_id is not null and staff_id is null and guardian_id is null))");

        foreach (['staff_id', 'guardian_id', 'student_id'] as $column) {
            // The ON CONFLICT target IdentityBinder inserts against.
            DB::statement("create unique index school_logins_{$column}_user_unique on school_logins (school_id, {$column}, user_id) where {$column} is not null");
        }

        DefinerFunctions::allowLookup('school_logins');
    }

    public function down(): void
    {
        Schema::dropIfExists('school_logins');
    }
};

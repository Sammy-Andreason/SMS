<?php

declare(strict_types=1);

use App\Modules\People\GuardianRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The guardian's slot on the student's form, Father, Mother or Guardian (owner decision O22), at most one of
     * each per student; links made before this have none. relationship says how the person in the Guardian slot
     * is related to the student (free text).
     */
    public function up(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->enum_check('role', GuardianRole::class)->nullable();
            $table->text('relationship')->nullable();
            $table->uniqueWhere('guardian_students_school_id_student_id_role_unique', ['school_id', 'student_id', 'role'], 'role is not null');
        });
    }

    public function down(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->dropIndex('guardian_students_school_id_student_id_role_unique');
            $table->dropColumn(['role', 'relationship']);
        });
    }
};

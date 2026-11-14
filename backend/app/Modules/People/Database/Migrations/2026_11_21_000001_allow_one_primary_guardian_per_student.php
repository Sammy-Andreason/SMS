<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A student has at most one primary guardian (Task 14 M11). LinkGuardian moves the flag; this is the backstop.
     */
    public function up(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->uniqueWhere('guardian_students_school_id_student_id_primary_unique', ['school_id', 'student_id'], 'is_primary');
        });
    }

    public function down(): void
    {
        Schema::table('guardian_students', function (Blueprint $table) {
            $table->dropIndex('guardian_students_school_id_student_id_primary_unique');
        });
    }
};

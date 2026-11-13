<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Which guardians a student has (a guardian may have several students: siblings). Written by LinkGuardian. */
    public function up(): void
    {
        Schema::create('guardian_students', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('guardian_id', 'guardians');
            $table->tenantForeign('student_id', 'students');
            $table->boolean('is_primary')->default(false);
            $table->unique(['school_id', 'guardian_id', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guardian_students');
    }
};

<?php

declare(strict_types=1);

use App\Modules\People\StudentImportStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Draft. One upload of the student import (Task 16): the file's rows between validation and commit, and what
     * validation found. rows holds CIDs, so it is an encrypted array (text) and is set to null on commit, or when
     * the import fails (nothing left to commit). errors is row number => messages, and never holds a CID. Not
     * audited: the students, guardians and enrolments the commit creates are.
     */
    public function up(): void
    {
        Schema::create('student_imports', function (Blueprint $table) {
            $table->tenant();
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum_check('status', StudentImportStatus::class);
            $table->text('rows')->nullable();
            $table->jsonb('errors')->default('{}');
            $table->jsonb('summary')->default('{}');
            $table->timestampTz('committed_at')->nullable();

            $table->index('uploaded_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_imports');
    }
};

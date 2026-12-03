<?php

declare(strict_types=1);

use App\Modules\Fees\OpeningImportStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Draft (C15). One upload of the student opening balances import, as the student import (Task 16): the sheet's
     * rows between validation and commit, and what validation found. rows names students by admission number with
     * what they owed: an encrypted array (text), set to null on commit or when the import fails. errors is row
     * number => messages; summary the counts and totals. Not audited: the charges and credits the commit makes are.
     */
    public function up(): void
    {
        Schema::create('fee_opening_imports', function (Blueprint $table) {
            $table->tenant();
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->enum_check('status', OpeningImportStatus::class);
            $table->text('rows')->nullable();
            $table->jsonb('errors')->default('{}');
            $table->jsonb('summary')->default('{}');
            $table->timestampTz('committed_at')->nullable();

            $table->index('uploaded_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_opening_imports');
    }
};

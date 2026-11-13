<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Which subjects a class is taught (permanent, not per year). */
    public function up(): void
    {
        Schema::create('class_subjects', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('class_id', 'classes');
            $table->tenantForeign('subject_id', 'subjects');
            $table->unique(['school_id', 'class_id', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_subjects');
    }
};

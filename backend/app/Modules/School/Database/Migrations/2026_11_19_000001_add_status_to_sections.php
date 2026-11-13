<?php

declare(strict_types=1);

use App\Modules\School\SectionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A section made by mistake is voided, never deleted (owner decision O12, ARCHITECTURE 3.4): it keeps its row
     * and its history, and its name in the class and year is free again, so the right section can be created.
     * The name stays unique among the sections that are not void.
     */
    public function up(): void
    {
        Schema::table('sections', function (Blueprint $table) {
            $table->enum_check('status', SectionStatus::class)->default(SectionStatus::Active->value);
            $table->dropUnique(['school_id', 'academic_year_id', 'class_id', 'name']);
            $table->uniqueWhere('sections_unique_name', ['school_id', 'academic_year_id', 'class_id', 'name'], "status <> 'void'");
        });
    }

    public function down(): void
    {
        Schema::table('sections', function (Blueprint $table) {
            $table->dropIndex('sections_unique_name');
            $table->unique(['school_id', 'academic_year_id', 'class_id', 'name']);
            $table->dropColumn('status');
        });
    }
};

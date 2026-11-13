<?php

declare(strict_types=1);

use App\Modules\School\AcademicYearStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One school's academic years: never overlapping, at most one current (ARCHITECTURE 3.6). */
    public function up(): void
    {
        // A trusted extension (PostgreSQL 13+): the database owner may create it. Needed to mix = on school_id with && on dates.
        Schema::ensureExtensionExists('btree_gist');

        Schema::create('academic_years', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->enum_check('status', AcademicYearStatus::class);
            $table->unique(['school_id', 'name']);
            $table->checkConstraint('dates_check', 'ends_on > starts_on');
            $table->noOverlappingDates('starts_on', 'ends_on');
            $table->uniqueWhere('academic_years_one_current', ['school_id'], "status = 'current'");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_years');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A section stays the section of the year and class it was created for: enrolment placements point at it as
     * such (ARCHITECTURE 3.6), and nothing re-checks them when the section changes. A mistaken section is
     * deleted and created again (3.4, Draft).
     */
    public function up(): void
    {
        Schema::table('sections', function (Blueprint $table) {
            $table->immutableColumns(['academic_year_id', 'class_id']);
        });
    }

    public function down(): void
    {
        Schema::table('sections', function (Blueprint $table) {
            $table->dropImmutableColumns();
        });
    }
};

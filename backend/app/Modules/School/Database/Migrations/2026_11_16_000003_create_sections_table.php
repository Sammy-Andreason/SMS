<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A class's section in one academic year, with its class facilitator (a staff member of the same school). */
    public function up(): void
    {
        Schema::create('sections', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('academic_year_id', 'academic_years');
            $table->tenantForeign('class_id', 'classes');
            $table->text('name');
            $table->tenantForeign('class_facilitator_staff_id', 'staff', nullable: true);
            $table->unique(['school_id', 'academic_year_id', 'class_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sections');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Works during student breaks" on the staff record (staff working calendar, design 2026-12-18): whether the
     * person's working days run through student breaks and the gap between academic years, or follow the school days.
     * Yes unless said: 000003 sets it to no for the staff who hold the facilitator role.
     */
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->boolean('works_during_breaks')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropColumn('works_during_breaks');
        });
    }
};

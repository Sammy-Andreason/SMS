<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Master. A staff member's position from a date (Stage 2 part 2, P3, ruling T8): the one in force on a day is the
     * row with the greatest effective_from on or before it. One row per staff member and date; a second change on
     * the same date updates that row. Written only by ChangeStaffPosition.
     */
    public function up(): void
    {
        Schema::create('staff_positions', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->text('title');
            $table->text('department')->nullable();
            $table->date('effective_from');

            $table->unique(['school_id', 'staff_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_positions');
    }
};

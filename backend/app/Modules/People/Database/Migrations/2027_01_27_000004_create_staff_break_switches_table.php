<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fact. The history of "works during student breaks" (staff working calendar, review I1): one row each time a
     * staff member's switch is set, with the day it takes effect. The value in force on a day is the row with the
     * latest effective_from on or before it (the latest written, by id, when two share a day); before a person's
     * first row they follow the school days. So a change applies from the day it is made and never rewrites the days
     * before it. Insert-only: a history is never corrected, only added to. Written only by SaveStaff, together with
     * staff.works_during_breaks (the value now), and by 000005 for the staff already there.
     */
    public function up(): void
    {
        Schema::create('staff_break_switches', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->boolean('works_during_breaks');
            $table->date('effective_from');

            $table->index(['school_id', 'staff_id', 'effective_from']);

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_break_switches');
    }
};

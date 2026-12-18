<?php

declare(strict_types=1);

use App\Modules\People\StaffEndKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A contract or probation end the principals were reminded of (P5, T13; Fact, insert-only): the staff member, which
     * end, its date and when the reminder went. One per staff member, kind and date (the unique key): a later run, or
     * two at once, finds it and tells nobody again; a changed date is a new row and a new reminder. Written by
     * RemindStaffEndDates only.
     */
    public function up(): void
    {
        Schema::create('staff_end_reminders', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->enum_check('kind', StaffEndKind::class);
            $table->date('ends_on');
            $table->timestampTz('sent_at');

            $table->unique(['school_id', 'staff_id', 'kind', 'ends_on'], 'staff_end_reminders_once_unique');

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_end_reminders');
    }
};

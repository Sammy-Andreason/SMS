<?php

declare(strict_types=1);

use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A staff member's day (plan L3, T1, T32, T33; Master): present, on leave or absent, and who said so: the person
     * checking in (with the server's time), the office, or an approved leave request. At most one row a person a day
     * (the unique key); a day with no row is "not marked" on a school day. The Leave module owns it (N1).
     */
    public function up(): void
    {
        Schema::create('staff_attendance_days', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->date('date');
            $table->enum_check('status', StaffDayStatus::class);
            $table->enum_check('source', StaffDaySource::class);
            $table->timestampTz('checked_in_at')->nullable();
            $table->foreignUuid('marked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();

            $table->unique(['school_id', 'staff_id', 'date'], 'staff_attendance_days_once_unique');
            // Everyone's day (StaffDayStatuses::forDay).
            $table->index(['school_id', 'date']);
            $table->index('marked_by_user_id');
            $table->checkConstraint('check_in', "source <> 'check_in' or (status = 'present' and checked_in_at is not null)");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_attendance_days');
    }
};

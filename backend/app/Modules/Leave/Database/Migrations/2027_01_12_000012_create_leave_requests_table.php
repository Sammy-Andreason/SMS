<?php

declare(strict_types=1);

use App\Modules\Leave\LeaveRequestStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A staff member's leave request (plan L2 makes the table, L4 asks, L5 decides; N11): its type, first and last day,
     * a half day, its days (counted when asked, a multiple of 0.5), the leave year it is charged to (that of its first
     * day, T22), the reason, and where it stands. The id is the client's uuid. Approvable: once decided, what was decided
     * never changes. Two waiting or approved requests of one person never share a day (the exclusion constraint), and
     * the status agrees with the decision: approved and rejected only with that decision, waiting and cancelled with
     * none (T30: approved leave is never cancelled).
     */
    public function up(): void
    {
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantForeign('leave_type_id', 'leave_types');
            $table->date('from_date');
            $table->date('to_date');
            $table->boolean('half_day');
            $table->decimal('days', 5, 1);
            $table->smallInteger('leave_year');
            $table->text('reason');
            $table->enum_check('status', LeaveRequestStatus::class);
            $table->timestampTz('cancelled_at')->nullable();
            $table->approvable(decides: ['staff_id', 'leave_type_id', 'from_date', 'to_date', 'half_day', 'days', 'leave_year']);

            // The waiting days of a person's type and year (LeaveBalances).
            $table->index(['school_id', 'staff_id', 'leave_type_id', 'leave_year']);
            $table->checkConstraint('dates', 'to_date >= from_date');
            $table->checkConstraint('half_day', 'not half_day or (to_date = from_date and days = 0.5)');
            $table->checkConstraint('days', 'days > 0 and mod(days * 2, 1) = 0');
            $table->checkConstraint('status_decision', "(status = 'approved') = (decision is not distinct from 'approved') and (status = 'rejected') = (decision is not distinct from 'rejected')");
            $table->checkConstraint('cancelled', "(status = 'cancelled') = (cancelled_at is not null)");
            $table->noOverlappingDates('from_date', 'to_date', ['staff_id'], "status in ('waiting', 'approved')");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_requests');
    }
};

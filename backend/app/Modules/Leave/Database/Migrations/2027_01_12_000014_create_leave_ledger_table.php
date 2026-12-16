<?php

declare(strict_types=1);

use App\Modules\Leave\LedgerKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The leave ledger (plan L2, T18, T19; Fact, insert-only): every change to a staff member's days of one leave type
     * in one leave year, a multiple of 0.5 and never 0. A balance is the sum of its lines; no column anywhere holds one.
     * Each line points at what made it by a real column (N4), CHECKed against its kind: a grant (positive) and a
     * carry-forward at an opening; days taken (negative) by a request; a lapse (negative) at an opening or by a request
     * held back in a closed year; an adjustment by hand, with its note and neither. A request has at most one line (it
     * is taken or lapses, once), and an opening at most one of each kind in each year. Written by LeaveLedgerWriter
     * only, under the staff member's row lock (an architecture rule keeps every other writer out).
     */
    public function up(): void
    {
        Schema::create('leave_ledger', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('staff_id', 'staff');
            $table->tenantForeign('leave_type_id', 'leave_types');
            $table->smallInteger('leave_year');
            $table->enum_check('kind', LedgerKind::class);
            $table->decimal('days', 5, 1);
            $table->tenantForeign('opening_id', 'leave_year_openings', nullable: true);
            $table->tenantForeign('leave_request_id', 'leave_requests', nullable: true);
            $table->text('note')->nullable();
            $table->foreignUuid('recorded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('recorded_on');
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('recorded_by_user_id');

            // A balance and its parts (LeaveBalances).
            $table->index(['school_id', 'staff_id', 'leave_type_id', 'leave_year']);
            $table->uniqueWhere('leave_ledger_request_once', ['school_id', 'leave_request_id'], 'leave_request_id is not null');
            $table->uniqueWhere('leave_ledger_opening_once', ['school_id', 'opening_id', 'kind', 'leave_year'], 'opening_id is not null');
            $table->checkConstraint('days', 'days <> 0 and mod(days * 2, 1) = 0');
            $table->checkConstraint('grant', "kind <> 'grant' or (days > 0 and opening_id is not null and leave_request_id is null)");
            $table->checkConstraint('taken', "kind <> 'taken' or (days < 0 and leave_request_id is not null and opening_id is null)");
            $table->checkConstraint('carry_forward', "kind <> 'carry_forward' or (opening_id is not null and leave_request_id is null)");
            $table->checkConstraint('lapse', "kind <> 'lapse' or (days < 0 and (opening_id is null) <> (leave_request_id is null))");
            $table->checkConstraint('adjust', "kind <> 'adjust' or (note is not null and opening_id is null and leave_request_id is null)");

            $table->insertOnly();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_ledger');
    }
};

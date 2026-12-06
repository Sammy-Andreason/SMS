<?php

declare(strict_types=1);

use App\Modules\Payables\Queries\Schema\BillTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An opening bill's second person (phase E review I1, ruling: build the control). An opening bill is approved and
     * posted (P12) when it is recorded; when it is above the school's approval limit, or its recorder last changed that
     * limit (M9, ApprovalGuard), `confirmation_required` is set when it is written and it is not paid until a holder of
     * payables.bill.approve who is none of its makers has confirmed it (ConfirmOpeningBill: `confirmed_by_user_id`,
     * `confirmed_at`, set once together). Only an opening bill needs it, and only one that needs it is confirmed.
     *
     * The freeze of a decided bill lets the two confirmation columns be set once (freezeRows re-declared with them), and
     * the guard of a bill waiting for a decision now lists what may move instead of what is held, so a column added to
     * bills later is held on a submitted bill by default (BillTriggers::submittedHeld, review "End of plan").
     */
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->boolean('confirmation_required')->default(false);
            $table->foreignUuid('confirmed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('confirmed_by_user_id');

            $table->checkConstraint('confirmation_only_opening', 'not confirmation_required or is_opening');
            $table->checkConstraint('confirmed_complete', '(confirmed_at is null) = (confirmed_by_user_id is null) and (confirmed_at is null or confirmation_required)');

            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason', 'confirmed_by_user_id', 'confirmed_at'], changeable: ['status'], when: "old.status in ('approved', 'rejected', 'void')", exitTo: ['status' => ['void']]);
        });

        BillTriggers::submittedHeld();
    }

    public function down(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->freezeRows(settableOnce: ['voided_at', 'voided_by_user_id', 'void_reason'], changeable: ['status'], when: "old.status in ('approved', 'rejected', 'void')", exitTo: ['status' => ['void']]);
            $table->dropCheckConstraint('confirmed_complete');
            $table->dropCheckConstraint('confirmation_only_opening');
            $table->dropConstrainedForeignId('confirmed_by_user_id');
            $table->dropColumn(['confirmation_required', 'confirmed_at']);
        });
    }
};

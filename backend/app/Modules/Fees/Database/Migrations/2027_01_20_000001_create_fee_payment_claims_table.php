<?php

declare(strict_types=1);

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\PaymentMethod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A parent's proof of a fee payment, sent from the app (F4; Master): for one child, the amount, mBoB or MPay, the
     * bank's journal number as typed and as compared (Calculation\BankRefKey), the day paid, the screenshot and a
     * note; who sent it and when. Accounts check it (F5): confirmed with the payment it was recorded as, or rejected
     * with a reason, by a user at a time (a check, not an approval: no `decided_*` columns, plan N10). Its id is the
     * phone's.
     *
     * While it waits, its journal number is taken: no second waiting claim in the school has the same key (two sent
     * at once; ClaimJournal reads the rest of the rule). A checked claim never changes again. A payment is the
     * outcome of one claim at most.
     */
    public function up(): void
    {
        Schema::create('fee_payment_claims', function (Blueprint $table) {
            $table->tenant();
            $table->tenantForeign('student_id', 'students');
            $table->tenantForeign('sent_by_guardian_id', 'guardians');
            $table->money('amount', positive: true);
            $table->enum_check('method', PaymentMethod::class);
            $table->text('journal_number');
            $table->text('journal_key');
            $table->date('paid_on');
            $table->tenantForeign('screenshot_file_id', 'files');
            $table->text('note')->nullable();
            $table->enum_check('status', ClaimStatus::class);
            $table->timestampTz('sent_at');
            $table->foreignUuid('checked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('checked_at')->nullable();
            $table->tenantForeign('fee_payment_id', 'fee_payments', nullable: true);
            $table->text('reject_reason')->nullable();
            // The FK to the global users table needs its own index (check 6); it cannot lead with school_id.
            $table->index('checked_by_user_id');
            $table->index(['school_id', 'status', 'sent_at']);
            $table->index(['school_id', 'student_id', 'id']);

            $table->uniqueWhere('fee_payment_claims_waiting_journal_once', ['school_id', 'journal_key'], "status = 'waiting'");
            $table->unique(['school_id', 'fee_payment_id']);

            $table->checkConstraint('method_from_the_app', "method in ('mbob', 'mpay')");
            $table->checkConstraint('journal_number_typed', "char_length(journal_number) between 1 and 40 and journal_key ~ '^[0-9]{5,12}$'");
            $table->checkConstraint('note_length', 'note is null or char_length(note) between 1 and 500');
            $table->checkConstraint('payment_when_confirmed', "(status = 'confirmed') = (fee_payment_id is not null)");
            $table->checkConstraint('reason_when_rejected', "(status = 'rejected') = (reject_reason is not null)");
            $table->checkConstraint('checked_unless_waiting', "(status = 'waiting') = (checked_at is null) and (checked_at is null) = (checked_by_user_id is null)");

            $table->freezeRows(when: "old.status <> 'waiting'");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_payment_claims');
    }
};

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesDepositReleases;
use App\Modules\Fees\Actions\Concerns\RecordsDecision;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\HeldAdvance;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Posting\DepositUsedForFees;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\ConstraintMode;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Approves a release of a security deposit still waiting (pilot plan B2.4b; spec 4.1, 4.2): by a holder of
 * fees.deposit.approve who is not its maker, even one holding both roles (D34, ApprovalGuard, asked first). Refused
 * unless it still waits (`decision`, `fees.deposit.release.not_requested`: a second click, or another approver
 * first); with a fees part above what the student owes now (`decision`, `fees.deposit.release.more_than_owed_now`:
 * charges were paid or cancelled since it was asked, so the accountant asks again; R119); with a refund part while the
 * student would still owe fees after the fees part, where the school has its no-due rule on (`decision`,
 * `fees.deposit.release.fees_owed_now`: fees came to be owed since it was asked); and in a closed month
 * (`entry_date`, `ledger.period_closed`). In one transaction, dated the school's today, in this order and no other
 * (review I7: RecordDeposit takes its `deposit` number before the journal's, and both are counter rows held to
 * commit, so the other order would deadlock against it):
 * 1. the locks: the student FOR KEY SHARE, every fee enrolment of theirs FOR UPDATE, the release FOR UPDATE
 *    (Concerns\HandlesDepositReleases::waitingRelease()); with a fees part, the payments holding the student's advance FOR
 *    UPDATE (ApplyAdvance::lockHeld()); then the month (Periods::lockOpen);
 * 2. with a fees part, its `DEP-` number, before anything is posted;
 * 3. with a fees part, one fee payment from the deposit (method `deposit`, no money account, no reference, received
 *    and entered today, recorded by the approver, that number, one line for the student, nothing allocated at
 *    receipt); then the release approved with its entry date and that payment (one save: from approval on the row is
 *    frozen);
 * 4. the journals: P21 for a damages part, then P22 for a fees part;
 * 5. ApplyAdvance::applyLocked() with the advance held and the new line, so the money settles the oldest open charges
 *    at once (P8 each). What the charges do not take stays the student's advance (R27).
 * The refund part posts nothing yet: it posts when it is marked paid (B2.5, P20). Auditable writes
 * `fees.deposit_release.approved`. The payment has no receipt (R112): nothing renders one.
 */
final readonly class ApproveDepositRelease
{
    use HandlesDepositReleases;
    use RecordsDecision;

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private ApprovalGuard $guard,
        private Periods $periods,
        private Numbering $numbering,
        private Poster $poster,
        private ApplyAdvance $advance,
    ) {}

    public function handle(FeeDepositRelease $release): FeeDepositRelease
    {
        $this->current->require();

        return Transactions::run(function () use ($release): FeeDepositRelease {
            $locked = self::waitingRelease($this->guard, $release);
            $today = CalendarDay::of($this->clock->today());
            $usesFees = $locked->fees_amount->isPositive();
            $held = [];
            if ($usesFees) {
                $held = ApplyAdvance::lockHeld($locked->student_id, $today);
            }
            $owed = self::owedNow($locked->student_id, $today, $usesFees ? $held : null);
            if ($locked->fees_amount->compare($owed) > 0) {
                throw new FieldError('decision', 'fees.deposit.release.more_than_owed_now');
            }
            // The school's no-due rule again: fees may have come to be owed since it was asked.
            $left = self::duesLeft($locked->refund_amount, $locked->fees_amount, $owed);
            if ($left !== null) {
                throw new FieldError('decision', 'fees.deposit.release.fees_owed_now', $left);
            }
            $year = $this->periods->lockOpen($today);
            $payment = null;
            $line = null;
            if ($usesFees) {
                // The number before any journal's (step 2).
                $number = DepositNumbers::next($this->numbering, $year);
                $payment = FeePayment::query()->create([
                    'receipt_no' => $number,
                    'received_on' => $today->toDateString(),
                    'entry_date' => $today->toDateString(),
                    'method' => PaymentMethod::Deposit,
                    'amount' => $locked->fees_amount,
                    'recorded_by_user_id' => (string) Auth::id(),
                    'recorded_at' => now(),
                    // Every payment carries one; nothing reads a payment from the deposit's (its release is its form).
                    'payload_hash' => hash('sha256', (string) Str::uuid7()),
                ]);
                $line = FeePaymentLine::query()->create(['fee_payment_id' => $payment->id, 'student_id' => $locked->student_id, 'amount' => $locked->fees_amount]);
                ConstraintMode::check('fee_payment_lines_sum');
            }
            self::recordDecision($this->guard, $locked, ApprovalDecision::Approved, [
                'status' => DepositReleaseStatus::Approved,
                'entry_date' => $today->toDateString(),
                'fee_payment_id' => $payment?->id,
            ], null);

            if ($locked->damages_amount->isPositive()) {
                $this->poster->post(DepositKept::request($locked->id, $locked->student_id, $locked->damages_amount, $today, (string) __('fees.deposit.release.kept_journal')));
            }
            if ($payment !== null) {
                $this->poster->post(DepositUsedForFees::request($payment->id, $locked->student_id, $locked->fees_amount, $today, (string) __('fees.deposit.release.fees_journal', ['number' => $payment->receipt_no])));
                $this->advance->applyLocked($locked->student_id, $today, [...$held, new HeldAdvance($line->id, $payment->id, $today, $locked->fees_amount)]);
            }
            self::syncFrom($release, $locked);

            return $locked;
        });
    }
}

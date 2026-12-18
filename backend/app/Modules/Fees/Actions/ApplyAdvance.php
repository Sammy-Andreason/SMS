<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\Allocator;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\HeldAdvance;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Advance applied (design 3.8, 4.4 P8; D16): the money a student holds in advance used for their open charges, as of
 * $on (a calendar day of the school). The lines holding it are taken oldest payment first, each settling the open
 * charges oldest due first (Allocator::applyAdvance); each allocation is inserted (`at_receipt` false, allocated on
 * $on, by the user acting when there is one, a screen's or a dues run's in a request, C11 carry 1; else by the clerk
 * who recorded the payment: a job has nobody signed in) and posted (P8, `fees.allocation`, its id,
 * `applied`) on $on. Only money the books hold by $on (a payment entered on or before it, not voided) and only
 * charges issued by then. Returns how many allocations it made; none when nothing is held or nothing is open.
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, every fee enrolment of the student FOR UPDATE (step 4), the
 * payments whose lines it allocates from FOR UPDATE in id order (step 6: lockHeld), and only then the month
 * (Periods::lockOpen, step 7), refused (`entry_date`, `ledger.period_closed`) when $on's month is closed and there is
 * something to apply; with nothing held or nothing open the month is not asked. Under the fee enrolment locks the
 * held lines cannot change (every writer of a line's allocations, a void or a refund holds the student's fee
 * enrolments), so they are read once. GenerateDues calls lockHeld() before its own lockOpen and applyLocked() after
 * its charges (step 5); C11's Needs attention calls handle(), one student a call, each in its own transaction (or a
 * savepoint of the caller's: handle() assumes neither a fresh transaction nor that no other student's locks are
 * held, and a bulk caller goes in student id order). It checks no permission (a job runs it); a screen checks its own.
 *
 * Each held line places money by its own received day (Allocator::applyAdvance, OpenCharge::openFor(): pilot plan F2.2),
 * a "from the security deposit" payment's and an opening credit's as any other (R162). After the P8s, a plan discount
 * the pass earned is given on $on (SettlePlanDiscount), whichever caller ran the pass: handle(), GenerateDues,
 * AddAdHocCharge, ApproveDepositRelease. It takes no lock of its own.
 */
final readonly class ApplyAdvance
{
    public function __construct(private CurrentSchool $current, private Periods $periods, private Poster $poster, private SettlePlanDiscount $discounts) {}

    public function handle(string $studentId, CarbonImmutable $on): int
    {
        $this->current->require();
        $on = CalendarDay::of($on);

        return Transactions::run(function () use ($studentId, $on): int {
            if (FeeEnrolmentLocks::students([$studentId]) === []) {
                return 0;
            }
            FeeEnrolmentLocks::feeEnrolmentsOf([$studentId]);
            $applied = self::toApply($studentId, $on, self::lockHeld($studentId, $on));
            if ($applied === []) {
                return 0;
            }
            $this->periods->lockOpen($on);

            return $this->write($studentId, $on, $applied);
        });
    }

    /**
     * Step 6, under the caller's fee enrolment locks: the payments whose lines hold $studentId's advance as of $on
     * (a calendar day), locked FOR UPDATE in id order. Returns those lines, for applyLocked().
     *
     * @return list<HeldAdvance>
     */
    public static function lockHeld(string $studentId, CarbonImmutable $on): array
    {
        $held = Outstanding::heldAdvance($studentId, $on);
        FeeEnrolmentLocks::payments(array_map(fn (HeldAdvance $line): string => $line->paymentId, $held));

        return $held;
    }

    /**
     * After lockHeld() and the month locked open, inside the caller's transaction: $held (what lockHeld() returned)
     * applied to the student's open charges as of $on (a calendar day), each allocation posted. How many were made.
     *
     * @param  list<HeldAdvance>  $held
     */
    public function applyLocked(string $studentId, CarbonImmutable $on, array $held): int
    {
        Transactions::requireTransaction('ApplyAdvance::applyLocked()');

        return $this->write($studentId, $on, self::toApply($studentId, $on, $held));
    }

    /**
     * @param  list<HeldAdvance>  $held
     * @return list<array{lineId: string, chargeId: string, amount: Money}>
     */
    private static function toApply(string $studentId, CarbonImmutable $on, array $held): array
    {
        return $held === [] ? [] : Allocator::applyAdvance($held, Outstanding::openCharges([$studentId], $on)[$studentId] ?? []);
    }

    /** @param  list<array{lineId: string, chargeId: string, amount: Money}>  $applied */
    private function write(string $studentId, CarbonImmutable $on, array $applied): int
    {
        if ($applied === []) {
            return 0;
        }

        $lines = FeePaymentLine::query()->whereIn('id', array_column($applied, 'lineId'))->with('payment:id,recorded_by_user_id')->get()->keyBy('id');
        $charges = FeeCharge::query()->whereIn('id', array_column($applied, 'chargeId'))->get(['id', 'description'])->keyBy('id');
        // The acting user, as the module's other Actions take it (AccessContext); a job has none (simplify #14).
        $userId = AccessContext::current()?->userId;
        foreach ($applied as $part) {
            $allocation = FeeAllocation::query()->create([
                'fee_payment_line_id' => $part['lineId'],
                'fee_charge_id' => $part['chargeId'],
                'amount' => $part['amount'],
                'allocated_on' => $on->toDateString(),
                'at_receipt' => false,
                'by_user_id' => $userId ?? $lines[$part['lineId']]?->payment->recorded_by_user_id,
            ]);
            $description = (string) __('fees.advance.journal', ['charge' => $charges[$part['chargeId']]?->description]);
            $this->poster->post(AdvanceApplied::request($allocation->id, $studentId, $part['amount'], $on, $description));
        }
        // A plan discount the pass earned (pilot plan F2.2: P23 on $on, by the acting user or the payment's clerk), on
        // the charges it placed money on and every charge of the student with an offer (F2.2 review I1).
        $this->discounts->handle([...array_column($applied, 'chargeId'), ...SettlePlanDiscount::offeredTo([$studentId])], $on, $userId);

        return count($applied);
    }
}

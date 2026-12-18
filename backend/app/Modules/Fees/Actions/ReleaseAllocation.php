<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Posting\AllocationReleased;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Releases one allocation of a standing payment back to the student's advance (design 3.6, 4.4 P9): C10a's cancel of
 * a paid charge calls it, inside its own transaction or alone. A releasing row (insert-only: the same line, charge and
 * amount, `releases_allocation_id` the allocation; released at most once, whole, by the unique index) takes the
 * allocation out of force, dated today, by the signed-in user; P9 (`fees.allocation`, the releasing row's id,
 * `released`) moves the money from receivable to advance on that day; `fees.allocation.released` keeps the reason.
 * A voided payment's allocations are its void's (`fees.allocation.release.payment_voided`); one not in force, or a
 * releasing row itself, is refused (`fees.allocation.release.not_in_force`); the reason is required.
 *
 * It needs the signed-in user's fees.charge.adjust (the accountant's cancel that needs no approval) or
 * fees.cancellation.approve (the principal's approval, C10a), whose caller checks its own as well: so it is safe to
 * call on its own, and a support session, which holds neither, never moves a paid charge back to owed.
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, every fee enrolment of the student FOR UPDATE (step 4), the
 * payment FOR UPDATE (step 6: the line-usage trigger locks it at the insert), then today's month (step 7) before the
 * journal number. After P9, handle() (never release()) makes the charge's plan discount right, today, moving
 * in-time money past the net price back to advance first, as a void does (SettlePlanDiscount, pilot plan F2.3); the
 * payments that money came from are locked with the line's, in id order, at step 6.
 */
final readonly class ReleaseAllocation
{
    public const string AUDIT = 'fees.allocation.released';

    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private Periods $periods, private Poster $poster, private AuditWriter $audit, private SettlePlanDiscount $discounts) {}

    public function handle(FeeAllocation $allocation, string $reason): void
    {
        $this->current->require();
        // Its own check too (defence in depth): its caller checks its own (C10a: fees.cancellation.approve).
        $userId = AccessContext::requireAny(FeesPermission::CHARGE_ADJUST, FeesPermission::CANCELLATION_APPROVE)->userId;
        // At most 255 characters, as every other reason (phase C review M15).
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.allocation.release.reason_required'));

        Transactions::run(function () use ($allocation, $reason, $userId): void {
            $line = $allocation->line()->firstOrFail();
            FeeEnrolmentLocks::students([$line->student_id]);
            FeeEnrolmentLocks::feeEnrolmentsOf([$line->student_id]);
            // What the release does to the charge's plan discount, worked out under the step-4 locks (pilot plan F2.3):
            // late money released from a charge whose in-time money is past its net price moves the surplus back to
            // advance, as a void does (SettlePlanDiscount::rebalance()); those payments are locked with this one, in
            // id order (step 6).
            $rebalance = SettlePlanDiscount::afterRelease([$allocation->fee_charge_id], [$allocation->id])['rebalance'][$allocation->fee_charge_id] ?? [];
            FeeEnrolmentLocks::payments([$line->fee_payment_id, ...array_values(FeePaymentLine::query()->whereIn('id', array_map(fn (FeeAllocation $a): string => $a->fee_payment_line_id, $rebalance))->get(['fee_payment_id'])
                ->map(fn (FeePaymentLine $other): string => $other->fee_payment_id)->all())]);
            $today = CalendarDay::of($this->clock->today());
            $this->periods->lockOpen($today);
            $this->release($allocation, $line, $allocation->charge, $today, $userId, $reason);
            // Its plan discount made right today: the surplus moved, then taken back when in-time money went, given when
            // late money went and in-time money covers the net price. Never in release(): a cancellation plans its own.
            if ($rebalance !== []) {
                $this->discounts->rebalance($allocation->fee_charge_id, $rebalance, $today, $userId);
            }
            $this->discounts->handle([$allocation->fee_charge_id], $today, $userId);
        });
    }

    /**
     * The release itself, under the caller's transaction and locks (the student, their fee enrolments, the line's
     * payment and $today's month, held already: CancelCharge::apply() takes them for every release at once), its
     * reason checked by the caller and its permission by both (C10a N1): refused for a voided payment's allocation and one not in force;
     * the releasing row, P9 and `fees.allocation.released`. Returns the releasing row.
     */
    public function release(FeeAllocation $allocation, FeePaymentLine $line, FeeCharge $charge, CarbonImmutable $today, string $userId, string $reason): FeeAllocation
    {
        Transactions::requireTransaction('ReleaseAllocation::release()');
        // Its own check here too (C10a N1): release() is public, so a caller that forgets its own is still refused.
        AccessContext::requireAny(FeesPermission::CHARGE_ADJUST, FeesPermission::CANCELLATION_APPROVE);
        if (FeePayment::query()->whereKey($line->fee_payment_id)->whereNotNull('voided_at')->exists()) {
            throw new FieldError('allocation', 'fees.allocation.release.payment_voided');
        }
        if (! Outstanding::allocationsInForce()->whereKey($allocation->id)->exists()) {
            throw new FieldError('allocation', 'fees.allocation.release.not_in_force');
        }

        $release = FeeAllocation::releasing($allocation, $today, $userId);
        $description = (string) __('fees.allocation.release.journal', ['charge' => $charge->description]);
        $this->poster->post(AllocationReleased::request($release->id, $line->student_id, $allocation->amount, $today, $description));
        $this->audit->record(self::AUDIT, $allocation, after: ['release_id' => $release->id, 'amount' => $allocation->amount->chhetrum], reason: $reason);

        return $release;
    }
}

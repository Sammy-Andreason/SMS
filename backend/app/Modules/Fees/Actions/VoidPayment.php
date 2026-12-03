<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\AllocationReleased;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\JournalRef;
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
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/**
 * Voids a payment (design 3.14, 4.4 notes, 5.2; D20; D51: a bounced cheque is a voided payment), with a reason, in one
 * transaction: every allocation of its lines still in force released (a releasing row each, posting nothing of its
 * own), every journal of the payment reversed (event `voided`): its own (P6), each later "advance applied" of its
 * lines (P8), and each release made while it stood (P9, ReleaseAllocation), so the books are as if it had never been
 * recorded; then the three void columns set together, in one UPDATE (the `void_complete` CHECK), and
 * `fees.payment.voided` written with the reason. The receipt number is kept (its receipt reprints marked VOID,
 * Documents\VoidReceiptPdf); the bank journal number is free again (the duplicate index leaves voided payments out).
 *
 * Who (D20, allows()): on the school day it was recorded (`recorded_at` in the school's time zone), fees.payment.record
 * (the accountant who noticed a typing mistake at once); otherwise, or for anyone without that, fees.payment.void (the
 * principal). The reason is required (`reason`, `fees.payment.void.reason_required`), and a payment is voided once
 * (`payment`, `fees.payment.void.already_voided`, found under the lock), and not while a refund not rejected or void
 * holds part of one of its lines (`payment`, `fees.payment.void.refund_held`, under the lock too: RequestRefund takes
 * the same payment row; C10b; the trigger SettlementTriggers::VOID_WITHOUT_REFUNDS is the backstop).
 *
 * Lock order (design 5.5): the payment's students FOR KEY SHARE, every fee enrolment of theirs FOR UPDATE in id order
 * (step 4), the payment FOR UPDATE (step 6), then each reversal's month (step 7) before any journal number (step 8).
 * Each reversal is dated by the rule (design 3.14): the original's date while its month is open, else today; the
 * landing months are locked in date order, and the reversals posted in the order of those dates, so the months and
 * the journal counters of two financial years are always taken in one order. A release is dated as the reversal of the journal that made its allocation, so the subledger as of
 * any day agrees with the books as of it.
 */
final readonly class VoidPayment
{
    public const string AUDIT = 'fees.payment.voided';

    /** The source event of every reversal a void posts. */
    public const string EVENT = 'voided';

    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private Periods $periods, private Poster $poster, private AuditWriter $audit) {}

    /** Whether the signed-in user may void $payment now (D20): the screen asks this before it offers Void. */
    public function allows(FeePayment $payment): bool
    {
        return AccessContext::currentCan($this->permissionFor($payment));
    }

    public function handle(FeePayment $payment, string $reason): void
    {
        $this->current->require();
        $userId = AccessContext::require($this->permissionFor($payment))->userId;
        // At most 255 characters, as every other reason (phase C review M15).
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.payment.void.reason_required'));

        Transactions::run(function () use ($payment, $reason, $userId): void {
            // A payment's lines never change (insert-only), so its students are read before the locks.
            $lines = FeePaymentLine::query()->where('fee_payment_id', $payment->id)->orderBy('id')->get(['id', 'student_id']);
            $studentIds = array_values(array_unique($lines->map(fn (FeePaymentLine $line): string => $line->student_id)->all()));
            $lineIds = array_values($lines->map(fn (FeePaymentLine $line): string => $line->id)->all());
            FeeEnrolmentLocks::students($studentIds);
            FeeEnrolmentLocks::feeEnrolmentsOf($studentIds);
            $locked = FeePayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->voided_at !== null) {
                throw new FieldError('payment', 'fees.payment.void.already_voided');
            }
            // A refund holding part of a line (C10b) is the family's money asked back or paid back from this payment:
            // it is voided first (VoidRefund), so the books never refund money they no longer hold.
            if (FeeRefund::query()->whereIn('fee_payment_line_id', $lineIds)->whereIn('status', RefundStatus::holdingValues())->exists()) {
                throw new FieldError('payment', 'fees.payment.void.refund_held');
            }

            $allocations = FeeAllocation::query()->whereIn('fee_payment_line_id', $lineIds)->orderBy('id')->get();
            $reversals = $this->reversals($locked, $allocations);
            $releasedOn = [];
            foreach ($reversals as $reversal) {
                foreach ($reversal['allocations'] as $allocationId) {
                    $releasedOn[$allocationId] = $reversal['on'];
                }
            }

            // In force (Outstanding::allocationsInForce, over the rows read): releasing none, and released by none.
            $released = array_flip(array_filter($allocations->map(fn (FeeAllocation $a): ?string => $a->releases_allocation_id)->all(), is_string(...)));
            $inForce = $allocations->filter(fn (FeeAllocation $a): bool => $a->releases_allocation_id === null && ! isset($released[$a->id]));
            $today = CalendarDay::of($this->clock->today());
            foreach ($inForce as $allocation) {
                FeeAllocation::releasing($allocation, $releasedOn[$allocation->id] ?? $today, $userId);
            }

            foreach ($reversals as $reversal) {
                $this->poster->reverse($reversal['journal'], $reversal['on'], $reason, self::EVENT);
            }

            $locked->forceFill(['voided_at' => now(), 'voided_by_user_id' => $userId, 'void_reason' => $reason])->save();
            $this->audit->record(self::AUDIT, $locked, after: [
                'receipt_no' => $locked->receipt_no, 'amount' => $locked->amount->chhetrum, 'released' => $inForce->count(), 'reversed' => count($reversals),
            ], reason: $reason);
            $payment->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** fees.payment.record on the school day $payment was recorded, for one who has it; fees.payment.void otherwise. */
    private function permissionFor(FeePayment $payment): string
    {
        $sameDay = $this->clock->local($payment->recorded_at)->toDateString() === $this->clock->today()->toDateString();

        return $sameDay && AccessContext::currentCan(FeesPermission::PAYMENT_RECORD) ? FeesPermission::PAYMENT_RECORD : FeesPermission::PAYMENT_VOID;
    }

    /**
     * Every journal of the payment, each with the day its reversal lands and the allocations it made (the releases
     * are dated with it), in the order to post them: by that day, then the original's date, then its number. The
     * payment's own (P6, its allocations at receipt), each later P8 of its lines and each P9 of a release made while
     * it stood; read under the locks, before the void's own releases exist, in one read per kind (Poster::postedMany).
     *
     * A reversal lands on the original's date while its month is open, else on today (design 3.14). Each landing
     * month is then locked open in date order, today's last (today is never before an original), before any journal
     * number (step 7 before step 8; months always in date order, carry C7b N2). A month that closes between the
     * question and the lock is the ledger's refusal, as is today's month closed.
     *
     * @param  Collection<int, FeeAllocation>  $allocations  every allocation of the payment's lines
     * @return list<array{journal: JournalRef, on: CarbonImmutable, allocations: list<string>}>
     */
    private function reversals(FeePayment $payment, Collection $allocations): array
    {
        $applied = $allocations->filter(fn (FeeAllocation $a): bool => ! $a->at_receipt && $a->releases_allocation_id === null);
        $releases = $allocations->filter(fn (FeeAllocation $a): bool => $a->releases_allocation_id !== null);
        $p8 = $this->poster->postedMany(AdvanceApplied::SOURCE_TYPE, self::ids($applied), AdvanceApplied::EVENT);
        $p9 = $this->poster->postedMany(AllocationReleased::SOURCE_TYPE, self::ids($releases), AllocationReleased::EVENT);

        $found = [[$this->journal(PaymentRecorded::SOURCE_TYPE, $payment->id, PaymentRecorded::EVENT), self::ids($allocations->filter(fn (FeeAllocation $a): bool => $a->at_receipt))]];
        foreach ($applied as $allocation) {
            $found[] = [$p8[$allocation->id] ?? self::missing(AdvanceApplied::EVENT, $allocation->id), [$allocation->id]];
        }
        foreach ($releases as $release) {
            $found[] = [$p9[$release->id] ?? self::missing(AllocationReleased::EVENT, $release->id), []];
        }

        $today = CalendarDay::of($this->clock->today());
        $reversals = [];
        foreach ($found as [$journal, $made]) {
            $on = CalendarDay::of($journal->entryDate);
            $reversals[] = ['journal' => $journal, 'on' => $this->periods->isOpen($on) ? $on : $today, 'allocations' => $made];
        }
        usort($reversals, fn (array $a, array $b): int => [$a['on']->toDateString(), $a['journal']->entryDate->toDateString(), $a['journal']->journalNo]
            <=> [$b['on']->toDateString(), $b['journal']->entryDate->toDateString(), $b['journal']->journalNo]);

        foreach (array_unique(array_map(fn (array $reversal): string => $reversal['on']->toDateString(), $reversals)) as $day) {
            $this->periods->lockOpen(CarbonImmutable::parse($day));
        }

        return $reversals;
    }

    /**
     * @param  Collection<int, FeeAllocation>  $allocations
     * @return list<string>
     */
    private static function ids(Collection $allocations): array
    {
        return array_values($allocations->map(fn (FeeAllocation $a): string => $a->id)->all());
    }

    private static function missing(string $event, string $allocationId): never
    {
        throw new LogicException("The journal of fees.allocation {$allocationId} {$event} is missing.");
    }

    private function journal(string $sourceType, string $sourceId, string $event): JournalRef
    {
        return $this->poster->posted($sourceType, $sourceId, $event) ?? throw new LogicException("The journal of {$sourceType} {$sourceId} {$event} is missing.");
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\AdjustmentJournal;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\AllocationReleased;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SameDayRule;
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
 * the same payment row; C10b; the trigger SettlementTriggers::VOID_WITHOUT_REFUNDS is the backstop). A payment from the
 * security deposit is never voided here (`payment`, `fees.payment.void.from_deposit`; pilot plan B2.4a, R20): it is
 * the fees part of a release, undone with the release (VoidDepositRelease), and allows() answers false for it.
 *
 * Lock order (design 5.5): the payment's students FOR KEY SHARE, every fee enrolment of theirs FOR UPDATE in id order
 * (step 4), the payment FOR UPDATE (step 6), then each reversal's month (step 7) before any journal number (step 8).
 * Each reversal is dated by the rule (design 3.14): the original's date while its month is open, else today; the
 * landing months are locked in date order, and the reversals posted in the order of those dates, so the months and
 * the journal counters of two financial years are always taken in one order. A release is dated as the reversal of the journal that made its allocation, so the subledger as of
 * any day agrees with the books as of it.
 *
 * Plan discounts (pilot plan F2.3, SettlePlanDiscount): worked out under the step-4 locks, before anything is written,
 * as the charges will stand once the void's allocations are released (SettlePlanDiscount::afterRelease()). A discount
 * the rule no longer allows is taken back in the same sorted pass as the reversals: its P23 journal's reversal day
 * locked with theirs (its own day while its month is open, else today), raised to its charge's latest release day in
 * this void when that is later (review I2: never before the money it rested on went), and posted in its place among
 * them (R179). A charge whose in-time money the void leaves past its net price with no late money on it has that money
 * released and put back up to the net price (SettlePlanDiscount::rebalance(): its payments locked with this one, in id
 * order, step 6); then the discounts the rule now allows are given (SettlePlanDiscount::handle()), both on the void's
 * last day, or on the day the money left on the charge was booked or applied when that is later (F2.3 review I1: its
 * month locked in the same sorted pass), so every month it writes in is one the pass locked and none holds money the
 * books took in a later month (R180).
 */
final readonly class VoidPayment
{
    public const string AUDIT = 'fees.payment.voided';

    /** The source event of every reversal a void posts. */
    public const string EVENT = 'voided';

    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private SameDayRule $sameDay, private Periods $periods, private Poster $poster, private SourceJournals $journals, private AuditWriter $audit, private SettlePlanDiscount $discounts) {}

    /** Whether the signed-in user may void $payment now (D20): the screen asks this before it offers Void. */
    public function allows(FeePayment $payment): bool
    {
        return ! $payment->isFromDeposit() && AccessContext::currentCan($this->permissionFor($payment));
    }

    public function handle(FeePayment $payment, string $reason): void
    {
        $this->current->require();
        $userId = AccessContext::require($this->permissionFor($payment))->userId;
        // At most 255 characters, as every other reason (phase C review M15).
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.payment.void.reason_required'));
        // The method never changes (the row is frozen), so it is asked before any lock.
        if ($payment->isFromDeposit()) {
            throw new FieldError('payment', 'fees.payment.void.from_deposit');
        }

        Transactions::run(fn () => $this->voidWithin($payment, $reason, $userId));
    }

    /**
     * The void itself, in the caller's transaction and with no permission check of its own (pilot plan B2.5): the
     * locks, the refusals found under them (voided already, a refund holding part of a line), the releases, every
     * reversal, the void columns and the audit event. handle() calls it after its own checks; VoidDepositRelease calls
     * it for the payment from the deposit, with the release's own journals in $alsoReverse (P20, P21), so their
     * reversals join the payment's in the one sorted pass (review I7: every month locked in date order, and only then
     * any journal number), each under its own reversal event.
     *
     * @param  list<array{sourceType: string, sourceId: string, event: string, reversalEvent: string}>  $alsoReverse
     */
    public function voidWithin(FeePayment $payment, string $reason, string $userId, array $alsoReverse = []): void
    {
        // A payment's lines never change (insert-only), so its students are read before the locks.
        $lines = FeePaymentLine::query()->where('fee_payment_id', $payment->id)->orderBy('id')->get(['id', 'student_id']);
        $studentIds = array_values(array_unique($lines->map(fn (FeePaymentLine $line): string => $line->student_id)->all()));
        $lineIds = array_values($lines->map(fn (FeePaymentLine $line): string => $line->id)->all());
        FeeEnrolmentLocks::students($studentIds);
        FeeEnrolmentLocks::feeEnrolmentsOf($studentIds);
        // Under the fee enrolment locks the allocations of the lines hold (every writer of them takes those locks).
        $allocations = FeeAllocation::query()->whereIn('fee_payment_line_id', $lineIds)->orderBy('id')->get();
        // In force (Outstanding::allocationsInForce, over the rows read): releasing none, and released by none.
        $released = array_flip(array_filter($allocations->map(fn (FeeAllocation $a): ?string => $a->releases_allocation_id)->all(), is_string(...)));
        $inForce = $allocations->filter(fn (FeeAllocation $a): bool => $a->releases_allocation_id === null && ! isset($released[$a->id]));
        $discounts = SettlePlanDiscount::afterRelease(array_values($inForce->map(fn (FeeAllocation $a): string => $a->fee_charge_id)->all()), self::ids($inForce));
        $rebalanced = array_merge([], ...array_values($discounts['rebalance']));
        // Step 6: this payment and those whose money a rebalance moves, in id order.
        FeeEnrolmentLocks::payments([$payment->id, ...array_values(FeePaymentLine::query()->whereIn('id', array_map(fn (FeeAllocation $a): string => $a->fee_payment_line_id, $rebalanced))->get(['fee_payment_id'])
            ->map(fn (FeePaymentLine $line): string => $line->fee_payment_id)->all())]);
        $locked = FeePayment::query()->whereKey($payment->id)->firstOrFail();
        if ($locked->voided_at !== null) {
            throw new FieldError('payment', 'fees.payment.void.already_voided');
        }
        // A refund holding part of a line (C10b) is the family's money asked back or paid back from this payment:
        // it is voided first (VoidRefund), so the books never refund money they no longer hold.
        if (self::refundHeld($lineIds)) {
            throw new FieldError('payment', 'fees.payment.void.refund_held');
        }

        // The day each charge's money now stands from (F2.3 review I1): the newest of its allocations the void leaves
        // in force (the money a rebalance moves among them). A rebalance or a give on the charge is never dated before
        // it, so no month holds money the books took in a later one; its month is locked in the sorted pass.
        $chargeIds = array_values(array_unique($inForce->map(fn (FeeAllocation $a): string => $a->fee_charge_id)->all()));
        // Only a charge with an offer can have money moved or a discount given after the pass.
        $offered = array_values(FeeCharge::query()->whereKey($chargeIds)->whereNotNull('plan_discount_amount')->orderBy('id')->get(['id'])->map(fn (FeeCharge $charge): string => $charge->id)->all());
        $floors = self::floors($offered, self::ids($inForce));
        $held = [];
        $others = $this->others($alsoReverse);
        $reversals = $this->inOrder([...$this->reversals($locked, $allocations), ...$others, ...$this->takeBacks($discounts['takeBack'])], $floors, $held);
        $releasedOn = [];
        foreach ($reversals as $reversal) {
            foreach ($reversal['allocations'] as $allocationId) {
                $releasedOn[$allocationId] = $reversal['on'];
            }
        }
        $reversals = self::notBeforeRelease($reversals, $inForce, $releasedOn);

        $today = CalendarDay::of($this->clock->today());
        foreach ($inForce as $allocation) {
            FeeAllocation::releasing($allocation, $releasedOn[$allocation->id] ?? $today, $userId);
        }

        $this->post($reversals, $reason, $userId);

        // The void's last day, or the charge's money's own day when later (both days the pass locked): surplus in-time
        // money back to advance, then the discounts now earned given (F2.3; the take-backs were posted in the pass).
        $last = $reversals === [] ? $today : $reversals[count($reversals) - 1]['on'];
        $on = fn (string $chargeId): CarbonImmutable => isset($held[$chargeId]) && $held[$chargeId]->greaterThan($last) ? $held[$chargeId] : $last;
        foreach ($discounts['rebalance'] as $chargeId => $moved) {
            $this->discounts->rebalance($chargeId, $moved, $on($chargeId), $userId);
        }
        foreach ($chargeIds as $chargeId) {
            $this->discounts->handle([$chargeId], $on($chargeId), $userId);
        }

        $locked->markVoided($userId, $reason)->save();
        $this->audit->record(self::AUDIT, $locked, after: [
            'receipt_no' => $locked->receipt_no, 'amount' => $locked->amount->chhetrum, 'released' => $inForce->count(), 'reversed' => count($reversals) - count($others),
            // The caller's journals reversed in the same pass (a release's P20 and P21), counted apart (final review A, m21).
            ...($others === [] ? [] : ['also_reversed' => count($others)]),
        ], reason: $reason);
        $payment->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * The journals of $sources reversed in the one sorted pass voidWithin() uses (months in date order, then numbers),
     * for a caller with no payment to void (pilot plan B2.5: a release of a deposit with no fees part). In the caller's
     * transaction, after the caller's own locks.
     *
     * @param  list<array{sourceType: string, sourceId: string, event: string, reversalEvent: string}>  $sources
     */
    public function reverseWithin(array $sources, string $reason): void
    {
        $this->post($this->inOrder($this->others($sources)), $reason, null);
    }

    /**
     * Whether a refund not rejected or void holds part of one of $lineIds (C10b). VoidDepositRelease asks it first, to
     * refuse in its own words.
     *
     * @param  list<string>  $lineIds
     */
    public static function refundHeld(array $lineIds): bool
    {
        return FeeRefund::query()->whereIn('fee_payment_line_id', $lineIds)->whereIn('status', RefundStatus::holdingValues())->exists();
    }

    /** fees.payment.record on the school day $payment was recorded, for one who has it; fees.payment.void otherwise. */
    private function permissionFor(FeePayment $payment): string
    {
        return $this->sameDay->permission($payment->recorded_at, FeesPermission::PAYMENT_RECORD, FeesPermission::PAYMENT_VOID);
    }

    /**
     * Every journal of the payment, each with its reversal event and the allocations it made (the releases are dated
     * with its reversal); inOrder() posts them by the day each lands, then the original's date, then its number. The
     * payment's own (P6, its allocations at receipt), each later P8 of its lines and each P9 of a release made while
     * it stood; read under the locks, before the void's own releases exist, in one read per kind (SourceJournals::journals).
     * Not yet ordered: inOrder() dates and orders them with any other journals of the void.
     *
     * A reversal lands on the original's date while its month is open, else on today (design 3.14). The landing months
     * are locked in date order, today's last (today is never before an original), before any journal number (step 7
     * before step 8; carry C7b N2), each through Periods::lockReversalDay(), so a month that closes between the
     * question and the lock sends its reversal to today rather than refusing the void (review I3). Today's month closed
     * is the ledger's refusal.
     *
     * @param  Collection<int, FeeAllocation>  $allocations  every allocation of the payment's lines
     * @return list<array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null}>
     */
    private function reversals(FeePayment $payment, Collection $allocations): array
    {
        $applied = $allocations->filter(fn (FeeAllocation $a): bool => ! $a->at_receipt && $a->releases_allocation_id === null);
        $releases = $allocations->filter(fn (FeeAllocation $a): bool => $a->releases_allocation_id !== null);
        $p8 = $this->journals->journals(AdvanceApplied::SOURCE_TYPE, self::ids($applied), AdvanceApplied::EVENT);
        $p9 = $this->journals->journals(AllocationReleased::SOURCE_TYPE, self::ids($releases), AllocationReleased::EVENT);

        $found = [['journal' => $this->journal(PaymentRecorded::SOURCE_TYPE, $payment->id, PaymentRecorded::EVENT), 'event' => self::EVENT, 'allocations' => self::ids($allocations->filter(fn (FeeAllocation $a): bool => $a->at_receipt)), 'discount' => null]];
        foreach ($applied as $allocation) {
            $found[] = ['journal' => $p8[$allocation->id] ?? self::missing(AdvanceApplied::EVENT, $allocation->id), 'event' => self::EVENT, 'allocations' => [$allocation->id], 'discount' => null];
        }
        foreach ($releases as $release) {
            $found[] = ['journal' => $p9[$release->id] ?? self::missing(AllocationReleased::EVENT, $release->id), 'event' => self::EVENT, 'allocations' => [], 'discount' => null];
        }

        return $found;
    }

    /**
     * The plan discounts to take back (pilot plan F2.3), each its P23 journal's reversal in the sorted pass: dated and
     * locked as the others, posted through SettlePlanDiscount::takeBack().
     *
     * @param  list<FeeChargeAdjustment>  $discounts
     * @return list<array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null}>
     */
    private function takeBacks(array $discounts): array
    {
        return array_map(fn (FeeChargeAdjustment $discount): array => [
            'journal' => $this->journal(AdjustmentJournal::SOURCE_TYPE, $discount->id, AdjustmentJournal::EVENT), 'event' => ReverseAdjustment::EVENT, 'allocations' => [], 'discount' => $discount,
        ], $discounts);
    }

    /**
     * $reversals with each taking back of a discount moved to its charge's latest release day in this void when that is
     * later than its own (review I2: a discount given on 20 March rests on money released on 5 March and on later
     * money too, so it is taken back on 20 March; one given on 5 March of money released on 20 March, on 20 March),
     * then ordered again. Both days are ones the pass locked.
     *
     * @param  list<array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null, on: CarbonImmutable}>  $reversals
     * @param  Collection<int, FeeAllocation>  $inForce
     * @param  array<string, CarbonImmutable>  $releasedOn
     * @return list<array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null, on: CarbonImmutable}>
     */
    private static function notBeforeRelease(array $reversals, Collection $inForce, array $releasedOn): array
    {
        foreach ($reversals as $i => $reversal) {
            $discount = $reversal['discount'];
            if ($discount === null) {
                continue;
            }
            foreach ($inForce as $allocation) {
                $day = $releasedOn[$allocation->id] ?? null;
                if ($allocation->fee_charge_id === $discount->fee_charge_id && $day !== null && $day->greaterThan($reversals[$i]['on'])) {
                    $reversals[$i]['on'] = $day;
                }
            }
        }
        usort($reversals, self::byDay(...));

        return $reversals;
    }

    /**
     * Another document's journals to reverse with the payment's, each under its own reversal event (pilot plan B2.5).
     *
     * @param  list<array{sourceType: string, sourceId: string, event: string, reversalEvent: string}>  $sources
     * @return list<array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null}>
     */
    private function others(array $sources): array
    {
        return array_map(fn (array $source): array => [
            'journal' => $this->journal($source['sourceType'], $source['sourceId'], $source['event']), 'event' => $source['reversalEvent'], 'allocations' => [], 'discount' => null,
        ], $sources);
    }

    /**
     * $found with the day each reversal lands, in the order to post them. The months are locked in the order of the
     * days the reversals would land on (Periods::reversalDay, a plain read), so they are taken in date order, all of
     * them before any journal number; each lock then holds that day or, for a month closed meanwhile, today's
     * (Periods::lockReversalDay, review I3), and the reversals post in the order of the days held.
     *
     * With $floors (a charge's newest allocation left in force, F2.3 review I1), each floor's month is locked in the
     * same date order, as a reversal of that day would be (that day while its month is open, else today), and the day
     * held is given back in $held by charge id.
     *
     * @param  list<array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null}>  $found
     * @param  array<string, CarbonImmutable>  $floors
     * @param  array<string, CarbonImmutable>  $held
     *
     * @param-out array<string, CarbonImmutable>  $held
     *
     * @return list<array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null, on: CarbonImmutable}>
     */
    private function inOrder(array $found, array $floors = [], array &$held = []): array
    {
        $reversals = [];
        foreach ($found as $reversal) {
            $reversals[] = [...$reversal, 'on' => $this->periods->reversalDay($reversal['journal']->entryDate)];
        }
        usort($reversals, self::byDay(...));
        // Every day to lock, the reversals' in their order and the floors after them on a tie (usort is stable).
        $locks = [];
        foreach ($reversals as $i => $reversal) {
            $locks[] = ['day' => $reversal['on'], 'original' => $reversal['journal']->entryDate, 'reversal' => $i, 'charge' => null];
        }
        foreach ($floors as $chargeId => $day) {
            $locks[] = ['day' => $this->periods->reversalDay($day), 'original' => $day, 'reversal' => null, 'charge' => $chargeId];
        }
        usort($locks, fn (array $a, array $b): int => $a['day']->toDateString() <=> $b['day']->toDateString());
        $held = [];
        $days = [];
        foreach ($locks as $lock) {
            $day = $this->periods->lockReversalDay($lock['original']);
            if ($lock['reversal'] !== null) {
                $days[$lock['reversal']] = $day;
            } elseif ($lock['charge'] !== null) {
                $held[$lock['charge']] = $day;
            }
        }
        $locked = [];
        foreach ($reversals as $i => $reversal) {
            $locked[] = [...$reversal, 'on' => $days[$i] ?? $reversal['on']];
        }
        usort($locked, self::byDay(...));

        return $locked;
    }

    /**
     * Of $chargeIds, the day of the newest allocation in force on each, $releasing (this void's own) left out: the day
     * the money left on the charge was booked or applied (F2.3 review I1). Charges with none left out.
     *
     * @param  list<string>  $chargeIds
     * @param  list<string>  $releasing
     * @return array<string, CarbonImmutable>
     */
    private static function floors(array $chargeIds, array $releasing): array
    {
        $floors = [];
        foreach (Outstanding::allocationsInForce()->whereIn('fee_allocations.fee_charge_id', $chargeIds)->whereNotIn('fee_allocations.id', $releasing)->get(['fee_allocations.fee_charge_id', 'fee_allocations.allocated_on']) as $allocation) {
            $day = CalendarDay::of($allocation->allocated_on);
            $floors[$allocation->fee_charge_id] = isset($floors[$allocation->fee_charge_id]) && $floors[$allocation->fee_charge_id]->greaterThanOrEqualTo($day) ? $floors[$allocation->fee_charge_id] : $day;
        }

        return $floors;
    }

    /**
     * Each reversal posted on its day, in order.
     *
     * @param  list<array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null, on: CarbonImmutable}>  $reversals
     */
    private function post(array $reversals, string $reason, ?string $userId): void
    {
        foreach ($reversals as $reversal) {
            if ($reversal['discount'] !== null) {
                // Only a void takes a discount back here, and a void always names its user (F2.3 review M3).
                $this->discounts->takeBack($reversal['discount'], $reversal['on'], $userId ?? throw new LogicException('A plan discount is taken back only by a void, which names its user.'));

                continue;
            }
            $this->poster->reverse($reversal['journal'], $reversal['on'], $reason, $reversal['event']);
        }
    }

    /**
     * The order reversals post in: by the day each lands on, then the original's date, then its number.
     *
     * @param  array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null, on: CarbonImmutable}  $a
     * @param  array{journal: JournalRef, event: string, allocations: list<string>, discount: FeeChargeAdjustment|null, on: CarbonImmutable}  $b
     */
    private static function byDay(array $a, array $b): int
    {
        return [$a['on']->toDateString(), $a['journal']->entryDate->toDateString(), $a['journal']->journalNo]
            <=> [$b['on']->toDateString(), $b['journal']->entryDate->toDateString(), $b['journal']->journalNo];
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
        return $this->journals->journal($sourceType, $sourceId, $event) ?? throw new LogicException("The journal of {$sourceType} {$sourceId} {$event} is missing.");
    }
}

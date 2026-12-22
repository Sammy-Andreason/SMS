<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\AdjustsCharges;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\CancellationPlan;
use App\Modules\Fees\Calculation\CancellationStep;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\LeaverCancellation;
use App\Modules\Fees\CancellationStepKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\ChargeCancelled;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use LogicException;

/**
 * Cancels a charge, or part of it (design 3.6, 4.4, 6.3; D22): all that is not already cancelled or written off
 * (no amount and no month), an amount of its gross, or the gross of its months from $fromMonth to its last (a plan
 * charge's, not part cancelled already: review C1; a charge with no months has none). fees.charge.adjust, with a
 * reason.
 *
 * While nothing is paid on the charge and today is in its issue month, it is cancelled at once and the cancellation
 * adjustment returned. Otherwise (design 6.3) a request is written, for the principal (fees.cancellation.approve,
 * ApproveAdjustmentRequest), and returned; which of the two is decided under the locks, so an at-once cancellation
 * never has an allocation to release. A charge with a request waiting is refused (`charge`, `fees.adjustment.open_request`).
 *
 * Cancelling (apply(), for this and for the approval) follows CancellationPlan in one transaction, every step dated
 * today: the allocations to release go back to advance (ReleaseAllocation::release(), P9), the charge's concession
 * adjustments are reversed (ReverseAdjustment), a plan discount in force is taken back (SettlePlanDiscount::takeBack(),
 * pilot plan F2.3), the gross is cancelled (a `cancellation` adjustment, P4), the
 * concessions are written again for the part kept (P3), and the money released is put back on the charge up to what
 * it still owes (P8: D22, fees paid are not refunded). `fees.charge.cancelled` is written. The charge row and its
 * months stay, so generation never issues those months again.
 *
 * Idempotent by the form's id (design 5.3, Platform\Database\FormId): the request, or the cancellation adjustment,
 * is saved under the id the form made, so a resent save returns it; another submission under the id is refused
 * (`form`, `fees.cancel.changed`). An at-once cancellation's month is the one its `fees.charge.cancelled` event
 * recorded (the row holds none: review M4). Not under Transactions::flat (Concerns\AdjustsCharges).
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, every fee enrolment of the student FOR UPDATE (Concerns\
 * AdjustsCharges), and, when cancelling, the payments of the allocations released FOR UPDATE in id order (step 6),
 * then today's month (step 7), before any journal number.
 */
final readonly class CancelCharge
{
    use AdjustsCharges;

    public const string AUDIT = 'fees.charge.cancelled';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private Periods $periods,
        private Poster $poster,
        private ReleaseAllocation $release,
        private ReverseAdjustment $reverse,
        private AuditWriter $audit,
        private SettlePlanDiscount $discounts,
    ) {}

    public function handle(FeeCharge $charge, ?Money $amount, ?CarbonImmutable $fromMonth, string $reason, ?string $id = null): FeeAdjustmentRequest|FeeChargeAdjustment
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::CHARGE_ADJUST)->userId;
        $invalid = new FieldError('form', 'fees.cancel.id_invalid');
        $id = FormId::newOrValid($id, $invalid);
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.cancel.reason_required'));
        if ($amount !== null && $fromMonth !== null) {
            throw new FieldError('amount', 'fees.cancel.amount_or_month');
        }
        if ($amount !== null && ! $amount->isPositive()) {
            throw new FieldError('amount', 'fees.cancel.amount_positive');
        }
        $fromMonth = $fromMonth === null ? null : CalendarDay::of($fromMonth);
        $sameRequest = self::sameRequest($charge, $amount, $fromMonth, $reason);
        $sameCancellation = self::sameCancellation($charge, $amount, $fromMonth, $reason);

        return self::requestOnce(
            fn (): FeeAdjustmentRequest|FeeChargeAdjustment => $this->write($charge, $amount, $fromMonth, $reason, $id, $userId, $sameRequest, $sameCancellation),
            fn (QueryException $e): FeeAdjustmentRequest|FeeChargeAdjustment|null => FormId::isIdViolation($e, 'fee_adjustment_requests')
                ? FormId::answer($e, FeeAdjustmentRequest::query(), $id, $sameRequest, self::changed(), $invalid)
                : FormId::answer($e, FeeChargeAdjustment::query(), $id, $sameCancellation, self::changed(), $invalid),
        );
    }

    /**
     * Cancels the charge by $steps (CancellationPlan, worked out under the caller's locks), today, as $userId, who
     * must hold fees.charge.adjust or fees.cancellation.approve (its own check, review M2): the payments released
     * locked and today's month locked open before anything is written, then each step. Returns the cancellation
     * adjustment, saved under $adjustmentId when given and naming $request when it is an approval's; a leaver's
     * settlement marks it ($leaving: its first month, C11 fix round 1).
     *
     * @param  list<CancellationStep>  $steps
     * @param  array{0: CarbonImmutable, 1?: CarbonImmutable}|null  $leaving
     */
    public function apply(FeeCharge $charge, array $steps, string $reason, string $userId, ?string $adjustmentId = null, ?FeeAdjustmentRequest $request = null, ?CarbonImmutable $fromMonth = null, ?array $leaving = null, ?CarbonImmutable $leftOn = null): FeeChargeAdjustment
    {
        return $this->perform($charge, $steps, $reason, $userId, $adjustmentId, $request, $fromMonth, $leaving, $leftOn)
            ?? throw new LogicException('A cancellation plan always cancels.');
    }

    /**
     * The locks of a leaver's settlement or a re-issue (design 5.5; review I2, M3), one sequence for all the charges
     * of $enrolment's student: the student FOR KEY SHARE, the People enrolment FOR SHARE (so its status and leaving day,
     * read here, hold until the commit: a re-admission or another leave waits), then every fee enrolment of the student
     * FOR UPDATE. Returns the enrolment as it is under the lock.
     */
    public static function lockForSettlement(Enrolment $enrolment): Enrolment
    {
        Transactions::requireTransaction('CancelCharge::lockForSettlement()');
        FeeEnrolmentLocks::students([$enrolment->student_id]);
        $locked = Enrolment::query()->whereKey($enrolment->id)->sharedLock()->firstOrFail();
        FeeEnrolmentLocks::feeEnrolmentsOf([$enrolment->student_id]);

        return $locked;
    }

    /**
     * settleLocked() for each of $charges in turn, under the caller's lockForSettlement() (simplify C12 #8: SettleLeaver
     * and SettleAwayMonths), $decide giving each charge's settlement from its facts; how many were cancelled at once
     * and how many asked of the principal.
     *
     * @param  iterable<FeeCharge>  $charges
     * @param  Closure(FeeCharge, ChargeFacts): ?LeaverCancellation  $decide
     * @return array{cancelled: int, requested: int}
     */
    public function settleEach(iterable $charges, Closure $decide, string $reason, string $userId, CarbonImmutable $leftOn): array
    {
        $done = ['cancelled' => 0, 'requested' => 0];
        foreach ($charges as $charge) {
            $made = $this->settleLocked($charge, fn (ChargeFacts $facts): ?LeaverCancellation => $decide($charge, $facts), $reason, $userId, $leftOn);
            if ($made instanceof FeeAdjustmentRequest) {
                $done['requested']++;
            } elseif ($made !== null) {
                $done['cancelled']++;
            }
        }

        return $done;
    }

    /**
     * A leaver's settlement of one charge, decided under the locks the caller took (lockForSettlement()): with a
     * request waiting, nothing (the principal decides it); otherwise $decide works the cancellation out of the
     * charge's facts as they are now (LeaverSettlement), and nothing when it no longer applies (paid meanwhile,
     * settled meanwhile: review I2). Then at once, or as a request where design 6.3 says (both marked with the
     * settlement's first month, review I3); by amount its concessions are written again by share. A settlement never
     * releases money paid (D22): a plan that would is a LogicException. A returned student's months away (C11 M6) mark
     * their last month too, on the request as on the adjustment. The mark keeps the day the student left,
     * $leftOn (C11 fix round 2, N10). fees.charge.adjust or fees.cancellation.approve, checked here as apply() does
     * (N9: the request path writes without reaching apply()).
     *
     * @param  Closure(ChargeFacts): ?LeaverCancellation  $decide
     */
    public function settleLocked(FeeCharge $charge, Closure $decide, string $reason, string $userId, ?CarbonImmutable $leftOn = null): FeeAdjustmentRequest|FeeChargeAdjustment|null
    {
        Transactions::requireTransaction('CancelCharge::settleLocked()');
        AccessContext::requireAny(FeesPermission::CHARGE_ADJUST, FeesPermission::CANCELLATION_APPROVE);
        if (ChargeFactsReader::openRequest($charge) !== null) {
            return null;
        }
        $facts = ChargeFactsReader::facts($charge);
        $settlement = $decide($facts);
        if ($settlement === null) {
            return null;
        }
        $gross = self::gross($facts, $settlement->amount, $settlement->fromMonth);
        $id = FormId::newOrValid(null, new FieldError('form', 'fees.cancel.id_invalid'));
        if (CancellationPlan::needsApproval($facts, $this->clock->today())) {
            return FeeAdjustmentRequest::submit($charge, AdjustmentKind::Cancellation, $gross, $settlement->fromMonth, $reason, $id, $userId, $settlement->leavingFrom, $leftOn, $settlement->leavingTo);
        }
        $steps = CancellationPlan::forRequest($facts, $gross, $settlement->fromMonth, byShare: $settlement->amount !== null);
        if (array_filter($steps, fn (CancellationStep $step): bool => $step->kind === CancellationStepKind::Release) !== []) {
            throw new LogicException('A leaver\'s settlement releases nothing paid.');
        }

        return $this->apply($charge, $steps, $reason, $userId, $id, null, $settlement->fromMonth, $settlement->leavingTo === null ? [$settlement->leavingFrom] : [$settlement->leavingFrom, $settlement->leavingTo], $leftOn);
    }

    /**
     * A re-issue's steps on $charge (LeaverSettlement::reissue(); ReissueCancelledMonths), on $on, under the caller's
     * locks and $on's month: the concessions reversed, the months away cancelled again (P4, marked $leaving: from the
     * first month away to the last), the concessions written again. Nothing is released. fees.charge.adjust or
     * fees.cancellation.approve, as apply(). The months away cancelled again are never more than what the re-issue
     * reversed of the charge, $reversed (re-review concern b: so it needs no request of its own; LeaverSettlement::reissue()
     * keeps within it, seed 252): a LogicException.
     *
     * @param  list<CancellationStep>  $steps
     * @param  array{0: CarbonImmutable, 1?: CarbonImmutable}|null  $leaving
     */
    public function rework(FeeCharge $charge, array $steps, string $reason, string $userId, ?array $leaving, Money $reversed): void
    {
        foreach ($steps as $step) {
            if ($step->kind === CancellationStepKind::Release || $step->kind === CancellationStepKind::PutBack) {
                throw new LogicException('A re-issue releases nothing paid.');
            }
            if ($step->kind === CancellationStepKind::Cancel && $step->amount->compare($reversed) > 0) {
                throw new LogicException('A re-issue cancels no more than it reversed.');
            }
        }
        $this->perform($charge, $steps, $reason, $userId, null, null, null, $leaving);
    }

    /**
     * @param  list<CancellationStep>  $steps
     * @param  array{0: CarbonImmutable, 1?: CarbonImmutable}|null  $leaving
     */
    private function perform(FeeCharge $charge, array $steps, string $reason, string $userId, ?string $adjustmentId, ?FeeAdjustmentRequest $request, ?CarbonImmutable $fromMonth, ?array $leaving, ?CarbonImmutable $leftOn = null): ?FeeChargeAdjustment
    {
        Transactions::requireTransaction('CancelCharge::apply()');
        AccessContext::requireAny(FeesPermission::CHARGE_ADJUST, FeesPermission::CANCELLATION_APPROVE);
        $today = CalendarDay::of($this->clock->today());
        $of = fn (CancellationStepKind $kind): array => array_values(array_filter($steps, fn (CancellationStep $step): bool => $step->kind === $kind));
        $ids = fn (CancellationStepKind $kind): array => array_map(fn (CancellationStep $step): string => (string) $step->id, $of($kind));

        $released = FeeAllocation::query()->whereIn('id', $ids(CancellationStepKind::Release))->with('line')->get()->keyBy('id');
        FeeEnrolmentLocks::payments(array_values($released->map(fn (FeeAllocation $allocation): string => $allocation->line->fee_payment_id)->all()));
        $this->periods->lockOpen($today);

        foreach ($ids(CancellationStepKind::Release) as $allocationId) {
            $allocation = $released[$allocationId] ?? throw new LogicException("Allocation {$allocationId} is not the charge's.");
            $this->release->release($allocation, $allocation->line, $charge, $today, $userId, $reason);
        }
        $concessions = FeeChargeAdjustment::query()->whereIn('id', $ids(CancellationStepKind::ReverseConcession))->get()->keyBy('id');
        $this->reverse->all(array_map(fn (string $id): FeeChargeAdjustment => $concessions[$id] ?? throw new LogicException("Adjustment {$id} is not the charge's."), $ids(CancellationStepKind::ReverseConcession)), $today, $reason, $userId);
        // A plan discount in force, taken back after the concessions and before the cancellation that ends its offer
        // (pilot plan F2.3, R31): a planned step, the only place a cancellation takes it back (never the release above).
        $discounts = FeeChargeAdjustment::query()->whereIn('id', $ids(CancellationStepKind::ReverseDiscount))->where('fee_charge_id', $charge->id)->get()->keyBy('id');
        foreach ($ids(CancellationStepKind::ReverseDiscount) as $id) {
            $this->discounts->takeBack($discounts[$id] ?? throw new LogicException("Adjustment {$id} is not the charge's."), $today, $userId);
        }

        $head = $charge->head;
        $cancellation = null;
        foreach ($of(CancellationStepKind::Cancel) as $step) {
            $cancellation = FeeChargeAdjustment::record($charge->id, AdjustmentKind::Cancellation, $step->amount, $today, $reason, $userId, $adjustmentId, request: $request, monthsFrom: $fromMonth, leaving: $leaving, leftOn: $leftOn);
            $description = (string) __('fees.cancel.journal', ['charge' => $charge->description]);
            // An opening balance's charge was never income: its cancellation corrects opening equity (ruling C14 M2).
            $this->poster->post(ChargeCancelled::of($charge->source, $cancellation->id, $charge->student_id, $head->income_account_id, $step->amount, $today, $description));
        }
        $conceded = $this->concede($charge, $of(CancellationStepKind::Concede), $today, $reason, $userId);
        $putBack = Money::zero();
        foreach ($of(CancellationStepKind::PutBack) as $step) {
            $line = ($released[(string) $step->id] ?? throw new LogicException("Allocation {$step->id} was not released."))->line;
            $allocation = FeeAllocation::query()->create(['fee_payment_line_id' => $line->id, 'fee_charge_id' => $charge->id, 'amount' => $step->amount, 'allocated_on' => $today->toDateString(), 'at_receipt' => false, 'by_user_id' => $userId]);
            $this->poster->post(AdvanceApplied::request($allocation->id, $charge->student_id, $step->amount, $today, (string) __('fees.advance.journal', ['charge' => $charge->description])));
            $putBack = $putBack->plus($step->amount);
        }

        if ($cancellation !== null) {
            $this->audit->record(self::AUDIT, $charge, after: [
                'adjustment_id' => $cancellation->id,
                'amount' => $cancellation->amount->chhetrum,
                'months_from' => $fromMonth?->toDateString(),
                'leaving_from' => isset($leaving[0]) ? $leaving[0]->toDateString() : null,
                'leaving_to' => isset($leaving[1]) ? $leaving[1]->toDateString() : null,
                'released' => $released->count(),
                'reversed' => $concessions->count(),
                'discount_taken_back' => $discounts->count(),
                'conceded' => $conceded->chhetrum,
                'put_back' => $putBack->chhetrum,
                'request_id' => $request?->id,
            ], reason: $reason);
        }

        return $cancellation;
    }

    /**
     * Writes each `concede` step of $steps on $charge (a concession adjustment of the step's concession, P3), effective
     * and posted on $on, by $userId, under the caller's locks and $on's month: a cancellation's concessions on the part
     * kept, and a re-issue's given back. Returns what was conceded in all. fees.charge.adjust or
     * fees.cancellation.approve, as apply() (review M12).
     *
     * @param  list<CancellationStep>  $steps
     */
    private function concede(FeeCharge $charge, array $steps, CarbonImmutable $on, string $reason, string $userId): Money
    {
        $conceded = Money::zero();
        foreach ($steps as $step) {
            $concession = FeeChargeAdjustment::record($charge->id, AdjustmentKind::Concession, $step->amount, $on, $reason, $userId, concessionId: $step->id);
            $this->poster->post(ConcessionApplied::request($concession->id, $charge->student_id, $charge->head->concession_account_id, $step->amount, $on, (string) __('fees.cancel.concession_journal', ['charge' => $charge->description])));
            $conceded = $conceded->plus($step->amount);
        }

        return $conceded;
    }

    /**
     * The gross the cancellation takes (CancellationPlan::gross), checked: a month only on a charge with months, a
     * first of month inside them, and not on a charge part cancelled already; something left that is not cancelled
     * or written off; no more than that.
     */
    public static function gross(ChargeFacts $facts, ?Money $amount, ?CarbonImmutable $fromMonth): Money
    {
        if ($fromMonth !== null) {
            if ($facts->months === null || $facts->coversFrom === null || $facts->coversTo === null) {
                throw new FieldError('from_month', 'fees.cancel.no_months');
            }
            if ($fromMonth->day !== 1 || $fromMonth->lessThan($facts->coversFrom) || $fromMonth->greaterThan($facts->coversTo)) {
                throw new FieldError('from_month', 'fees.cancel.month_outside');
            }
            if (CancellationPlan::partCancelled($facts)) {
                throw new FieldError('from_month', 'fees.cancel.already_part_cancelled');
            }
        }
        $open = CancellationPlan::open($facts);
        if (! $open->isPositive()) {
            throw new FieldError('charge', 'fees.cancel.nothing_open');
        }
        $gross = CancellationPlan::gross($facts, $amount, $fromMonth);

        return $gross->compare($open) <= 0 ? $gross : throw new FieldError('amount', 'fees.cancel.more_than_open');
    }

    /**
     * The checks and the write, inside the transaction and under the locks.
     *
     * @param  Closure(FeeAdjustmentRequest): bool  $sameRequest
     * @param  Closure(FeeChargeAdjustment): bool  $sameCancellation
     */
    private function write(FeeCharge $charge, ?Money $amount, ?CarbonImmutable $fromMonth, string $reason, string $id, string $userId, Closure $sameRequest, Closure $sameCancellation): FeeAdjustmentRequest|FeeChargeAdjustment
    {
        self::lockCharge($charge);
        $existing = FormId::find(FeeAdjustmentRequest::query(), $id, $sameRequest, self::changed())
            ?? FormId::find(FeeChargeAdjustment::query(), $id, $sameCancellation, self::changed());
        if ($existing !== null) {
            return $existing;
        }
        self::noOpenRequest(ChargeFactsReader::openRequest($charge));

        $facts = ChargeFactsReader::facts($charge);
        $gross = self::gross($facts, $amount, $fromMonth);
        if (CancellationPlan::needsApproval($facts, $this->clock->today())) {
            return FeeAdjustmentRequest::submit($charge, AdjustmentKind::Cancellation, $gross, $fromMonth, $reason, $id, $userId);
        }

        return $this->apply($charge, CancellationPlan::forRequest($facts, $gross, $fromMonth), $reason, $userId, $id, null, $fromMonth);
    }

    /** Another submission under the form's id. */
    private static function changed(): FieldError
    {
        return new FieldError('form', 'fees.cancel.changed');
    }

    /**
     * Whether a request saved under the form's id is this submission: a cancellation of this charge, from the same
     * month, for the reason given, and of the amount given when one was.
     *
     * @return Closure(FeeAdjustmentRequest): bool
     */
    private static function sameRequest(FeeCharge $charge, ?Money $amount, ?CarbonImmutable $fromMonth, string $reason): Closure
    {
        return fn (FeeAdjustmentRequest $request): bool => $request->kind === AdjustmentKind::Cancellation
            && [$request->fee_charge_id, $request->months_from?->toDateString(), $request->reason] === [$charge->id, $fromMonth?->toDateString(), $reason]
            && ($amount === null || $request->amount->equals($amount));
    }

    /**
     * Whether an adjustment saved under the form's id is this submission's cancellation (made at once): of this charge,
     * for the reason given, of the amount given when one was, and from the month its event recorded.
     *
     * @return Closure(FeeChargeAdjustment): bool
     */
    private static function sameCancellation(FeeCharge $charge, ?Money $amount, ?CarbonImmutable $fromMonth, string $reason): Closure
    {
        return fn (FeeChargeAdjustment $adjustment): bool => $adjustment->kind === AdjustmentKind::Cancellation
            && $adjustment->reverses_adjustment_id === null
            && [$adjustment->fee_charge_id, $adjustment->reason] === [$charge->id, $reason]
            && ($amount === null || $adjustment->amount->equals($amount))
            && self::cancelledFrom($adjustment) === $fromMonth?->toDateString();
    }

    /** The month an at-once cancellation was made from, as its `fees.charge.cancelled` event recorded it (null: none). */
    private static function cancelledFrom(FeeChargeAdjustment $adjustment): ?string
    {
        $after = AuditEvent::query()->where('action', self::AUDIT)->where('subject_id', $adjustment->fee_charge_id)->where('after->adjustment_id', $adjustment->id)->value('after');
        $month = is_array($after) ? ($after['months_from'] ?? null) : null;

        return is_string($month) ? $month : null;
    }
}

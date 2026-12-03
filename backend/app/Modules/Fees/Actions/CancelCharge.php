<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\AdjustsCharges;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\CancellationPlan;
use App\Modules\Fees\Calculation\CancellationStep;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\CancellationStepKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\ChargeCancelled;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Fees\Queries\ChargeState;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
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
 * adjustments are reversed (ReverseAdjustment), the gross is cancelled (a `cancellation` adjustment, P4), the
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
     * adjustment, saved under $adjustmentId when given and naming $request when it is an approval's.
     *
     * @param  list<CancellationStep>  $steps
     */
    public function apply(FeeCharge $charge, array $steps, string $reason, string $userId, ?string $adjustmentId = null, ?FeeAdjustmentRequest $request = null, ?CarbonImmutable $fromMonth = null): FeeChargeAdjustment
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

        $head = $charge->head;
        $cancellation = null;
        foreach ($of(CancellationStepKind::Cancel) as $step) {
            $cancellation = FeeChargeAdjustment::record($charge->id, AdjustmentKind::Cancellation, $step->amount, $today, $reason, $userId, $adjustmentId, request: $request);
            $this->poster->post(ChargeCancelled::request($cancellation->id, $charge->student_id, $head->income_account_id, $step->amount, $today, (string) __('fees.cancel.journal', ['charge' => $charge->description])));
        }
        $conceded = Money::zero();
        foreach ($of(CancellationStepKind::Concede) as $step) {
            $concession = FeeChargeAdjustment::record($charge->id, AdjustmentKind::Concession, $step->amount, $today, $reason, $userId, concessionId: $step->id);
            $this->poster->post(ConcessionApplied::request($concession->id, $charge->student_id, $head->concession_account_id, $step->amount, $today, (string) __('fees.cancel.concession_journal', ['charge' => $charge->description])));
            $conceded = $conceded->plus($step->amount);
        }
        $putBack = Money::zero();
        foreach ($of(CancellationStepKind::PutBack) as $step) {
            $line = ($released[(string) $step->id] ?? throw new LogicException("Allocation {$step->id} was not released."))->line;
            $allocation = FeeAllocation::query()->create(['fee_payment_line_id' => $line->id, 'fee_charge_id' => $charge->id, 'amount' => $step->amount, 'allocated_on' => $today->toDateString(), 'at_receipt' => false, 'by_user_id' => $userId]);
            $this->poster->post(AdvanceApplied::request($allocation->id, $charge->student_id, $step->amount, $today, (string) __('fees.advance.journal', ['charge' => $charge->description])));
            $putBack = $putBack->plus($step->amount);
        }

        $cancellation ?? throw new LogicException('A cancellation plan always cancels.');
        $this->audit->record(self::AUDIT, $charge, after: [
            'adjustment_id' => $cancellation->id,
            'amount' => $cancellation->amount->chhetrum,
            'months_from' => $fromMonth?->toDateString(),
            'released' => $released->count(),
            'reversed' => $concessions->count(),
            'conceded' => $conceded->chhetrum,
            'put_back' => $putBack->chhetrum,
            'request_id' => $request?->id,
        ], reason: $reason);

        return $cancellation;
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
        self::noOpenRequest(ChargeState::openRequest($charge));

        $facts = ChargeState::facts($charge);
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

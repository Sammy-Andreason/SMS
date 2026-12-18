<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\CancellationPlan;
use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Calculation\InstalmentAmount;
use App\Modules\Fees\Calculation\MonthRange;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeClassAcceptance;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\DuesInputs;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * "Correct the price" (design 4.3, O9; C11 fix round 1, ruling I7): a charge priced for another class than its
 * enrolment's now is put right for its months not yet past, by posting the difference: the charge is priced as dues
 * generation would price it for the class now (DuesInputs::pricedAfresh(): the schedule line of that class, the plan's
 * discount, the same months), and the difference's share of those months (from today's month to the charge's last)
 * is either a charge by hand for them (dearer: AddAdHocCharge's path, covering them, due today, advance applied as
 * generation would) or cancelled by amount (cheaper: CancelCharge, at once or for the principal under design 6.3).
 * The months already past keep their price. fees.charge.adjust, with a reason.
 *
 * It records that the correction was dealt with for the class now (FeeClassAcceptance, `corrected`), so the worklist
 * no longer lists the charge; a cancellation waiting for the principal names its request there, and a rejected one
 * lists the charge again. `fees.charge.price_corrected` (subject the charge: the class, the new price, the
 * difference posted, the charge or the cancellation made).
 *
 * Refused: a blank reason (`reason`, `fees.class_price.reason_required`); a charge not priced for another class
 * (`charge`, `fees.class_price.same_class`); one with a request waiting (`charge`, `fees.adjustment.open_request`);
 * every month of it past (`charge`, `fees.class_price.all_past`); one generation would not price for the class now,
 * or prices the same (`charge`, `fees.class_price.no_difference`).
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, the People enrolment FOR SHARE, the head FOR SHARE (the charge
 * by hand reads it), every fee enrolment of the student FOR UPDATE; then the Action that posts takes its own, the same
 * rows again, then the month and the numbers.
 */
final readonly class CorrectClassPrice
{
    public const string AUDIT = 'fees.charge.price_corrected';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private AddAdHocCharge $add,
        private CancelCharge $cancel,
        private AuditWriter $audit,
    ) {}

    public function handle(FeeCharge $charge, string $reason): FeeClassAcceptance
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::CHARGE_ADJUST)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.class_price.reason_required'));

        return Transactions::run(function () use ($charge, $reason, $userId): FeeClassAcceptance {
            FeeEnrolmentLocks::students([$charge->student_id]);
            $enrolment = Enrolment::query()->whereKey($charge->enrolment_id)->sharedLock()->firstOrFail();
            FeeHead::query()->whereKey($charge->fee_head_id)->sharedLock()->firstOrFail();
            FeeEnrolmentLocks::feeEnrolmentsOf([$charge->student_id]);
            $classId = AcceptClassPrice::otherClassOf($charge);
            if (ChargeFactsReader::openRequest($charge) !== null) {
                throw new FieldError('charge', 'fees.adjustment.open_request');
            }
            // Dealt with already for the class now (a second click, re-review N1): the record there is.
            $dealt = AcceptClassPrice::dealtWith($charge, $classId);
            if ($dealt !== null) {
                return $dealt;
            }

            $parts = self::onFooting($charge, self::priceNow($charge, $enrolment) ?? throw new FieldError('charge', 'fees.class_price.plan_changed'));
            $now = Money::sum(array_map(fn (ExpectedCharge $part): Money => $part->amount, $parts));
            $today = CalendarDay::of($this->clock->today())->startOfMonth();
            // The months not yet past (a once charge is charged in full and has none: the whole of it, D21, N2).
            $months = $charge->basis->isOnce() ? [] : MonthRange::monthsBetween(CalendarDay::of($charge->covers_from ?? $today), CalendarDay::of($charge->covers_to ?? $today));
            $ahead = array_values(array_filter($months, fn (CarbonImmutable $month): bool => ! $month->lessThan($today)));
            if (! $charge->basis->isOnce() && $ahead === []) {
                throw new FieldError('charge', 'fees.class_price.all_past');
            }
            // What those months should be charged for the class now, less what they are charged now (re-review P1, P4).
            // A cancellation of the charge that is not a correction's (by hand, by month or amount, a leaver's
            // settlement) takes its months out of both sides (C11 re-review Q1): each month not yet past is priced
            // afresh only on what of it is still charged.
            [$priced, $cancelledAhead] = self::keptAhead($charge, $parts, $months, count($ahead), $today);
            $delta = $priced->minusAllowingNegative(self::chargedFor($charge, $months, count($ahead), $today)->minusAllowingNegative($cancelledAhead));
            if ($delta->isZero()) {
                throw new FieldError('charge', 'fees.class_price.no_difference');
            }

            $first = $ahead[0] ?? null;
            $posted = ['difference_charge_id' => null, 'fee_charge_adjustment_id' => null, 'fee_adjustment_request_id' => null, 'months_from' => null];
            if ($delta->isPositive()) {
                $made = $this->add->write($charge->student_id, $charge->enrolment_id, FeeHead::query()->whereKey($charge->fee_head_id), $delta, CalendarDay::of($this->clock->today()),
                    (string) __('fees.class_price.difference', ['charge' => $charge->description]), $first, $first === null ? null : $charge->covers_to,
                    concessions: self::concessionsOn($charge, $delta));
                $posted['difference_charge_id'] = $made->id;
            } else {
                // A cheaper price is taken off the charge itself, for the months not yet past (kept on the record).
                $done = $this->cancel->handle($charge, Money::zero()->minusAllowingNegative($delta), null, $reason);
                $posted[$done instanceof FeeAdjustmentRequest ? 'fee_adjustment_request_id' : 'fee_charge_adjustment_id'] = $done->id;
                $posted['months_from'] = $first?->toDateString();
            }

            $corrected = FeeClassAcceptance::query()->create(['fee_charge_id' => $charge->id, 'class_id' => $classId, 'reason' => $reason, 'by_user_id' => $userId, 'corrected' => true, ...$posted]);
            $this->audit->record(self::AUDIT, $charge, after: ['class_id' => $classId, 'priced_now' => $now->chhetrum, 'difference' => $delta->chhetrum, 'dearer' => $delta->isPositive(), ...array_filter($posted)], reason: $reason);

            return $corrected;
        });
    }

    /**
     * $parts priced on the stored charge's footing (F2.1 review F1), judged from the stored charge itself (F2.2 review
     * I2): a charge issued in full, under a plan term asking for payment in time (issuedInFull()), is its full price,
     * whether it carries an offer or R43 left the offer off for its concessions (a 95% scholarship), so each part is its
     * full price (a part whose version takes the discount at issue too); one issued with the discount taken, or with
     * none, is its price at issue, so each part is its amount less the discount it was offered (a part whose version
     * asks for payment in time too). Each part keeps its months; nothing else of it is read.
     *
     * @param  non-empty-list<ExpectedCharge>  $parts
     * @return non-empty-list<ExpectedCharge>
     */
    private static function onFooting(FeeCharge $charge, array $parts): array
    {
        $rounding = RoundingMode::from(app(Settings::class)->string('fees.rounding'));
        $full = self::issuedInFull($charge);

        return array_map(fn (ExpectedCharge $part): ExpectedCharge => new ExpectedCharge($part->headId, $part->basis, $part->coversFrom, $part->coversTo, $part->months, $part->instalmentId, $part->scheduleLineId, $part->unitAmount,
            ! $full || $part->months === null ? $part->atIssueAmount : InstalmentAmount::of($part->unitAmount, $part->months, '0', $rounding),
            $part->issuedOn, $part->dueOn), $parts);
    }

    /**
     * Whether $charge was issued at the full price for a discount to be earned (pilot plan F2.1, R29): it carries an
     * offer, or the plan term it was priced under (its schedule line's version, its instalment's plan) asks for payment
     * within days, though R43 left the offer off. A charge issued under a term with no days had its discount, if any,
     * taken at issue.
     */
    private static function issuedInFull(FeeCharge $charge): bool
    {
        if ($charge->plan_discount_amount !== null) {
            return true;
        }
        if ($charge->fee_schedule_line_id === null || $charge->fee_plan_instalment_id === null) {
            return false;
        }

        return FeeSchedulePlanTerm::query()->whereNotNull('pay_by_days')
            ->whereIn('fee_schedule_version_id', FeeScheduleLine::query()->whereKey($charge->fee_schedule_line_id)->select('fee_schedule_version_id'))
            ->whereIn('plan', FeePlanInstalment::query()->whereKey($charge->fee_plan_instalment_id)->select('plan'))
            ->exists();
    }

    /**
     * Each month's price now, in order, of a charge priced now in parts: each part's amount spread over its own months.
     *
     * @param  list<ExpectedCharge>  $parts
     * @return list<Money>
     */
    private static function perMonth(array $parts): array
    {
        $months = [];
        foreach ($parts as $part) {
            array_push($months, ...$part->amount->allocate(array_fill(0, $part->months ?? 0, 1)));
        }

        return $months;
    }

    /** $amount's share for $ahead of its $count months (a once charge, no months: the whole). */
    private static function forMonths(Money $amount, int $count, int $ahead): Money
    {
        return $count === 0 ? $amount : $amount->allocate([$count - $ahead, $ahead])[1];
    }

    /**
     * What the charge's months not yet past are charged now (re-review P1): the charge's share for them, plus each
     * standing correction's difference charge's share for them of what is still not cancelled of it (P4: cancelled by
     * hand too), less each standing correction's cancellation of the charge, its share for them of the months it was for.
     *
     * @param  list<CarbonImmutable>  $months  the charge's months (none for a once charge)
     */
    private static function chargedFor(FeeCharge $charge, array $months, int $ahead, CarbonImmutable $today): Money
    {
        $charged = self::forMonths($charge->amount, count($months), $ahead);
        foreach (self::corrections($charge) as $row) {
            if ($row->difference_charge_id !== null) {
                $difference = FeeCharge::query()->findOrFail($row->difference_charge_id);
                $covered = $difference->covers_from === null || $difference->covers_to === null ? [] : MonthRange::monthsBetween(CalendarDay::of($difference->covers_from), CalendarDay::of($difference->covers_to));
                $inside = count(array_filter($covered, fn (CarbonImmutable $month): bool => ! $month->lessThan($today)));
                $charged = $charged->plus(self::forMonths(CancellationPlan::uncancelled(ChargeFactsReader::facts($difference)), count($covered), $inside));

                continue;
            }
            $cancelled = self::cancellationOf($row);
            if ($cancelled !== null) {
                $from = $row->months_from === null ? [] : array_values(array_filter($months, fn (CarbonImmutable $month): bool => ! $month->lessThan(CalendarDay::of($row->months_from))));
                $charged = $charged->minusAllowingNegative(self::forMonths($cancelled, count($from), min($ahead, count($from))));
            }
        }

        return $charged;
    }

    /**
     * The months not yet past priced for the class now on what of each is still charged, and what the charge's own
     * cancellations that are no correction's took of those months (C11 re-review Q1). Each such cancellation is
     * placed in its months where they are known (from its first month, a cancellation by month's or a leaver's
     * settlement's, to `leaving_to` or the charge's last month) and spread over all the charge's months where they
     * are not (by amount, by hand); each month's price now is then taken in the share of it still charged. With none,
     * the share of the price now for those months as before (forMonths). A once charge is one unit, ahead. The price
     * now of a charge priced now in parts (re-review R1) is each part's for its own months, never spread over all.
     *
     * @param  non-empty-list<ExpectedCharge>  $parts  the price now, by part
     * @param  list<CarbonImmutable>  $months  the charge's months (none for a once charge)
     * @return array{Money, Money}
     */
    private static function keptAhead(FeeCharge $charge, array $parts, array $months, int $ahead, CarbonImmutable $today): array
    {
        $cancellations = self::ownCancellations($charge);
        $units = $months === [] ? [$today] : $months;
        $count = count($units);
        $new = count($parts) === 1 ? $parts[0]->amount->allocate(array_fill(0, $count, 1)) : self::perMonth($parts);
        if ($cancellations === []) {
            return [count($parts) === 1 ? self::forMonths($parts[0]->amount, count($months), $ahead) : Money::sum(array_slice($new, $count - $ahead)), Money::zero()];
        }
        $first = $count - ($months === [] ? 1 : $ahead);
        $old = $charge->amount->allocate(array_fill(0, $count, 1));
        $taken = array_fill(0, $count, Money::zero());
        foreach ($cancellations as $cancellation) {
            $from = $cancellation->months_from ?? $cancellation->leaving_from;
            $in = [];
            foreach ($units as $i => $month) {
                if ($months === [] || $from === null || (! $month->lessThan(CalendarDay::of($from)) && ($cancellation->leaving_to === null || ! $month->greaterThan(CalendarDay::of($cancellation->leaving_to))))) {
                    $in[] = $i;
                }
            }
            if ($in === []) {
                continue;
            }
            foreach ($cancellation->amount->allocate(array_fill(0, count($in), 1)) as $j => $share) {
                $taken[$in[$j]] = $taken[$in[$j]]->plus($share);
            }
        }

        $priced = Money::zero();
        $cancelled = Money::zero();
        for ($i = $first; $i < $count; $i++) {
            $kept = $old[$i]->minusAllowingNegative($taken[$i])->max(Money::zero());
            $priced = $priced->plus($kept->isZero() ? Money::zero() : $new[$i]->allocate([$kept->chhetrum, $old[$i]->minus($kept)->chhetrum])[0]);
            $cancelled = $cancelled->plus($old[$i]->minus($kept));
        }

        return [$priced, $cancelled];
    }

    /**
     * The charge's cancellations in force that no standing correction made: by hand (by month or amount) or a
     * leaver's settlement.
     *
     * @return list<FeeChargeAdjustment>
     */
    private static function ownCancellations(FeeCharge $charge): array
    {
        $corrections = self::corrections($charge);
        $made = $corrections->pluck('fee_charge_adjustment_id')->filter()->all();
        $requests = $corrections->pluck('fee_adjustment_request_id')->filter()->all();

        return array_values(Outstanding::inForce()->where('fee_charge_adjustments.fee_charge_id', $charge->id)->where('fee_charge_adjustments.kind', AdjustmentKind::Cancellation)
            ->whereNotIn('fee_charge_adjustments.id', $made)
            ->where(fn (Builder $rows) => $rows->whereNull('fee_charge_adjustments.fee_adjustment_request_id')->orWhereNotIn('fee_charge_adjustments.fee_adjustment_request_id', $requests))
            ->orderBy('fee_charge_adjustments.id')->get()->all());
    }

    /** What a correction's cancellation of the charge took and is still in force (made at once, or its request approved), or null. */
    private static function cancellationOf(FeeClassAcceptance $row): ?Money
    {
        $adjustment = $row->fee_charge_adjustment_id !== null
            ? Outstanding::inForce()->whereKey($row->fee_charge_adjustment_id)->first()
            : ($row->fee_adjustment_request_id === null ? null : Outstanding::inForce()->where('fee_charge_adjustments.fee_adjustment_request_id', $row->fee_adjustment_request_id)->first());

        return $adjustment?->amount;
    }

    /** @return Collection<int, FeeClassAcceptance> the corrections of $charge that stand (none whose request was rejected), oldest first */
    private static function corrections(FeeCharge $charge): Collection
    {
        return FeeClassAcceptance::query()->where('fee_charge_id', $charge->id)->where('corrected', true)
            ->where(fn (Builder $standing) => $standing->whereNull('fee_adjustment_request_id')
                ->orWhereNotIn('fee_adjustment_request_id', FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Rejected)->select('id')))
            ->orderBy('id')->get();
    }

    /**
     * The student's percentage concessions in force on $charge, each its share of $difference (as a share of the
     * charge's amount): what a dearer difference carries (re-review N4). A fixed amount a month carries none: generation
     * for the class now would take the same amount off the higher price (P3, ruling).
     *
     * @return array<string, Money>
     */
    private static function concessionsOn(FeeCharge $charge, Money $difference): array
    {
        $facts = ChargeFactsReader::facts($charge);
        $conceded = [];
        foreach ($facts->adjustments as $adjustment) {
            $id = (string) $adjustment->concessionId;
            if ($adjustment->kind === AdjustmentKind::Concession && ($facts->concessions[$id] ?? null)?->method === ConcessionMethod::Percent) {
                $conceded[$id] = ($conceded[$id] ?? Money::zero())->plus($adjustment->amount);
            }
        }

        return array_filter(array_map(fn (Money $inForce): Money => $difference->allocate([$inForce->chhetrum, $charge->amount->minus($inForce)->chhetrum])[0], $conceded), fn (Money $share): bool => $share->isPositive());
    }

    /**
     * The charge's amount as dues generation would price it for the enrolment's class now (null: it would not). A plan
     * charge is priced for its own months under its own instalment (re-review R1): an instalment split by a price
     * change (I2) may be one charge and two parts now, or two charges and one run now, so the parts that tile the
     * charge's cover are its price now, each part for its own months. A month with no price now, or a plan changed
     * since (another instalment), is null. A once charge is the one expected charge with its cover, one part.
     *
     * @return non-empty-list<ExpectedCharge>|null the parts, in month order
     */
    private static function priceNow(FeeCharge $charge, Enrolment $enrolment): ?array
    {
        if ($charge->covers_from === null || $charge->covers_to === null) {
            return null;
        }
        $fe = FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->firstOrFail();
        $enrolment->loadMissing('academicYear');
        $from = CalendarDay::of($charge->covers_from);
        $to = CalendarDay::of($charge->covers_to);
        $inputs = DuesInputs::read($enrolment, $fe, new DuesContext);
        if ($charge->basis->isOnce()) {
            foreach ($inputs->pricedAfresh($to) as $expected) {
                if ($expected->headId === $charge->fee_head_id && $expected->coversFrom->toDateString() === $from->toDateString() && $expected->coversTo->toDateString() === $to->toDateString()) {
                    return [$expected];
                }
            }

            return null;
        }

        $parts = array_values(array_filter($inputs->pricedAfreshWithin($to, $charge->fee_head_id, $from, $to),
            fn (ExpectedCharge $expected): bool => $expected->instalmentId === $charge->fee_plan_instalment_id));
        $months = array_sum(array_map(fn (ExpectedCharge $expected): int => $expected->months ?? 0, $parts));

        return $parts === [] || $months !== count(MonthRange::monthsBetween($from, $to)) ? null : $parts;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\AcademicYearStatus;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Identity\SmsSwitch;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The Needs attention worklist (design 4.3, 7.1): a query over People's tables and Fees', so nothing is missed if a
 * listener fails. Each kind is a list of rows with its one action:
 *
 * - leavers(): fee enrolments of a left enrolment whose settlement would cancel something (LeaverCharges::plan()), only
 *   those with a charge covering a month after the leaving month walked (simplify #1);
 * - readmitted(): fee enrolments of an active enrolment with a settlement's cancellation in force reaching the month
 *   it came back (LeaverCharges::returnMonth(), reissuable()), each with that month and, when the settlement began
 *   before it, the first month away (cancelled again within what the settlement took, ReissueCancelledMonths, or
 *   never reversed: a monthly payer's own marks before the return; browser test I2);
 * - classCorrections(): charges priced from a schedule line for a class other than the enrolment's now (after
 *   ChangeClass, O9; FeeCharge::pricedForAnotherClass), not all cancelled, with no request waiting, not dealt with for
 *   that class (accepted or corrected: FeeClassAcceptance; a correction whose request was rejected is not);
 * - defaultPlans(): enrolments of the current year, active, still on the defaults (no fee enrolment yet, or one no
 *   one has confirmed: confirmed_by_user_id null);
 * - away(): fee enrolments (active, or left again: C12 review M4) with a gap in their placements (C11 M6: re-admitted
 *   before being settled; a settlement's mark is not looked for, but a gap a re-issue dealt with offers nothing,
 *   owner decision D1), whose months away (LeaverCharges::aways(), every gap, from the month after the one each
 *   leaving is charged through under the school's leaver rule, pilot plan F3.2) are still charged and unpaid in part at
 *   least (LeaverSettlement::away()), with the day they left, the first month away and the month they came back
 *   (Settle the months away, SettleAwayMonths);
 * - advance(): students holding advance (refunds asked for not counted, C10b) with a charge issued by today still
 *   owed, with what they hold: ApplyAdvance would use it.
 *
 * The leaver kinds never read a once charge (per year, on admission: D21). A class correction lists any charge from
 * the schedule, a once charge priced by class included: its price is the class's too (ruling C11-R3).
 *
 * - capStopped() (C13): the students the latest reminder run of the month was stopped at by the school's SMS cap
 *   (D31: the `skipped_cap` reminder it wrote where it stopped), until a later run is not stopped (the owner raised
 *   the cap) or the month turns; its one action is the reminders log.
 */
final class NeedsAttention
{
    /**
     * Each kind, in tab order (simplify C12 #10: the one list the tabs and the home card read): its route, its tab's
     * label (with :count), what it lists, and its home card line.
     */
    public const array KINDS = [
        'leavers' => ['route' => 'fees.attention', 'tab' => 'fees.attention.tabs.leavers', 'about' => 'fees.attention.about.leavers', 'home' => 'fees.attention.home.leavers'],
        'away' => ['route' => 'fees.attention.away', 'tab' => 'fees.attention.tabs.away', 'about' => 'fees.attention.about.away', 'home' => 'fees.attention.home.away'],
        'readmitted' => ['route' => 'fees.attention.readmitted', 'tab' => 'fees.attention.tabs.readmitted', 'about' => 'fees.attention.about.readmitted', 'home' => 'fees.attention.home.readmitted'],
        'class' => ['route' => 'fees.attention.class', 'tab' => 'fees.attention.tabs.class', 'about' => 'fees.attention.about.class', 'home' => 'fees.attention.home.class'],
        'plan' => ['route' => 'fees.attention.plan', 'tab' => 'fees.attention.tabs.plan', 'about' => 'fees.attention.about.plan', 'home' => 'fees.attention.home.plan'],
        'advance' => ['route' => 'fees.attention.advance', 'tab' => 'fees.attention.tabs.advance', 'about' => 'fees.attention.about.advance', 'home' => 'fees.attention.home.advance'],
        'cap' => ['route' => 'fees.attention.cap', 'tab' => 'fees.attention.tabs.cap', 'about' => 'fees.attention.about.cap', 'home' => 'fees.attention.home.cap'],
    ];

    /**
     * The kinds listed: all of KINDS, without the SMS cap's while SMS is off (SmsSwitch).
     *
     * @return array<string, array{route: string, tab: string, about: string, home: string}>
     */
    public static function kinds(): array
    {
        return SmsSwitch::on() ? self::KINDS : array_diff_key(self::KINDS, ['cap' => true]);
    }

    /**
     * The fee enrolments of leavers with something to settle, from the moment a leaving day is recorded, one in advance
     * included (LeaverCharges::leaving()); with $studentIds, only theirs. The SQL bounds by the
     * leaving month, a superset of what any leaver rule settles; LeaverCharges::plan() then keeps those whose
     * settlement, from the day they are charged through (pilot plan F3.1), cancels something, or who were settled for
     * a leaving day that was changed since (settling again undoes that first).
     *
     * @param  list<string>|null  $studentIds
     * @return list<string>
     */
    public static function leavers(?array $studentIds = null): array
    {
        // Settled for a leaving day changed since (LeaverCharges::stale()): read once for the whole list.
        $stale = LeaverCharges::staleEnrolments();
        $candidates = FeeEnrolment::query()->whereHas('enrolment', fn (Builder $enrolment) => LeaverCharges::leaving($enrolment)
            ->when($studentIds !== null, fn (Builder $theirs) => $theirs->whereIn('student_id', $studentIds ?? []))
            ->where(fn (Builder $either) => $either->whereExists(fn (QueryBuilder $later) => $later->selectRaw('1')->from('fee_charges')
                ->whereColumn('fee_charges.enrolment_id', 'enrolments.id')
                ->whereIn('fee_charges.basis', [FeeBasis::Plan->value, FeeBasis::AdHoc->value])
                ->whereIn('fee_charges.source', [ChargeSource::Schedule->value, ChargeSource::AdHoc->value])
                ->whereRaw("fee_charges.covers_to >= date_trunc('month', coalesce(enrolments.left_on, enrolments.leaving_on)) + interval '1 month'"))
                ->orWhereIn('enrolments.id', array_keys($stale))))
            ->with('enrolment')->orderBy('id')->get();

        // The leaver rule once, and each year's half-years once, only under the half-year rule.
        $rule = LeaverCharges::rule();
        $halfYears = [];
        $ids = [];
        foreach ($candidates as $fe) {
            $year = $fe->enrolment->academic_year_id;
            $through = LeaverCharges::throughOf(LeaverCharges::leavingDay($fe->enrolment), $rule, function () use (&$halfYears, $year): array {
                return $halfYears[$year] ??= LeaverCharges::halfYears($year);
            });
            if (isset($stale[$fe->enrolment_id]) || LeaverCharges::plan($fe->enrolment, $through) !== []) {
                $ids[] = $fe->id;
            }
        }

        return $ids;
    }

    /**
     * The enrolments with a settlement's cancellation in force on one of their charges.
     *
     * @return Builder<FeeChargeAdjustment>
     */
    private static function settledEnrolments(): Builder
    {
        return LeaverCharges::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')->select('fee_charges.enrolment_id');
    }

    /**
     * The fee enrolments of returned students with months to re-issue: the month each came back, and the first month
     * away that stays cancelled (null when none). A student whose leaving day, recorded in advance and settled, was
     * cancelled is listed the same way: back from the first month the settlement took, with no months away; and stays
     * listed when their enrolment is completed (promoted) before accounts charged those months again (whole-feature
     * review I2).
     *
     * @return array<string, array{back: CarbonImmutable, away: CarbonImmutable|null}> fee enrolment id => months
     */
    public static function readmitted(): array
    {
        $staleIds = LeaverCharges::staleEnrolments();
        $candidates = FeeEnrolment::query()
            ->where(fn (Builder $either) => $either
                ->where(fn (Builder $back) => $back->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->where('status', EnrolmentStatus::Active))->whereIn('enrolment_id', self::settledEnrolments()))
                ->orWhere(fn (Builder $done) => $done->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->where('status', EnrolmentStatus::Completed))->whereIn('enrolment_id', array_keys($staleIds))))
            ->with('enrolment.placements')->orderBy('id')->get();
        $marks = LeaverCharges::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->whereIn('fee_charges.enrolment_id', $candidates->pluck('enrolment_id'))
            ->selectRaw('fee_charges.enrolment_id, fee_charge_adjustments.leaving_from::text as leaving_from, coalesce(fee_charge_adjustments.leaving_to, fee_charges.covers_to)::text as reaches, fee_charge_adjustments.left_on::text as left_on')
            ->toBase()->get();

        $months = [];
        foreach ($candidates as $fe) {
            // Settled for a leaving day that was changed or cancelled since: one who stays is listed from the first
            // month that settlement took, all of it to charge again; one still leaving is on the leavers' list.
            if (isset($staleIds[$fe->enrolment_id])) {
                $stale = LeaverCharges::stale($fe->enrolment);
                $first = $stale->map(fn (FeeChargeAdjustment $mark): string => (string) $mark->leaving_from?->toDateString())->min();
                if ($fe->enrolment->leaving_on === null && is_string($first)) {
                    $months[$fe->id] = ['back' => CarbonImmutable::parse($first), 'away' => null];
                }

                continue;
            }
            $leftOn = LeaverCharges::leftOn($fe->enrolment_id);
            $back = LeaverCharges::returnMonth($fe->enrolment->placements, $leftOn);
            if ($back === null) {
                continue;
            }
            // Listed while a mark reaches the return (what a re-issue reverses). The months away start at the first
            // month any such mark took, or that the same settlement's marks before the return took: a monthly payer
            // has a mark per month, and those before the return are never reversed (browser test I2; display only).
            $reaching = false;
            $first = null;
            foreach ($marks as $mark) {
                /** @var object{enrolment_id: string, leaving_from: string, reaches: string, left_on: string|null} $mark */
                if ($mark->enrolment_id !== $fe->enrolment_id) {
                    continue;
                }
                $reaches = $mark->reaches >= $back->toDateString();
                $reaching = $reaching || $reaches;
                if ($reaches || ($mark->left_on !== null && $mark->left_on === $leftOn?->toDateString())) {
                    $from = CarbonImmutable::parse($mark->leaving_from);
                    $first = $first === null || $from->lessThan($first) ? $from : $first;
                }
            }
            if ($reaching && $first !== null) {
                $months[$fe->id] = ['back' => $back, 'away' => $first->lessThan($back) ? $first : null];
            }
        }

        return $months;
    }

    /**
     * The fee enrolments of students with a gap in their placements and months away still to cancel (picked by the gap,
     * not by the absence of a settlement's mark; a re-issue that left part of the months away owed, seed 252, does not
     * list them: LeaverCharges::awayCharges() leaves out a charge a re-issue dealt with for that return, owner decision
     * D1); with
     * $studentIds, only theirs.
     *
     * @param  list<string>|null  $studentIds
     *                                         Each gap says whether its return still waits for a re-issue (`reissue_first`, phase review I1): Settle the months
     *                                         away does nothing for it until then, but it stays listed, so its close stays held.
     * @return array<string, list<array{left: CarbonImmutable, from: CarbonImmutable, back: CarbonImmutable, reissue_first: bool}>> fee enrolment id => each gap with months to settle
     */
    public static function away(?array $studentIds = null): array
    {
        $candidates = FeeEnrolment::query()->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->whereIn('status', [EnrolmentStatus::Active, EnrolmentStatus::Left])
            ->when($studentIds !== null, fn (Builder $theirs) => $theirs->whereIn('student_id', $studentIds ?? []))
            ->whereExists(fn (QueryBuilder $gap) => $gap->selectRaw('1')->from('enrolment_placements as p1')->join('enrolment_placements as p2', 'p2.enrolment_id', '=', 'p1.enrolment_id')
                ->whereColumn('p1.enrolment_id', 'enrolments.id')->whereRaw("p2.starts_on >= date_trunc('month', p1.ends_on) + interval '2 months'")))
            ->with('enrolment.placements')->orderBy('id')->get();

        // The leaver rule once, and each year's half-years once, under the half-year rule or for a gap already settled
        // (pilot plan F3.2, R213).
        $rule = LeaverCharges::rule();
        $halfYears = [];
        // The first month away each leaving day was already settled from (F3.2 review I1), in one read.
        $decided = LeaverCharges::decided(array_values($candidates->map(fn (FeeEnrolment $fe): string => $fe->enrolment_id)->all()));
        $away = [];
        foreach ($candidates as $fe) {
            $year = $fe->enrolment->academic_year_id;
            $needed = $rule === LeaverChargedThrough::HalfYear || isset($decided[$fe->enrolment_id]);
            if ($needed) {
                $halfYears[$year] ??= LeaverCharges::halfYears($year);
            }
            $listed = [];
            foreach (LeaverCharges::aways($fe->enrolment->placements, $rule, $needed ? $halfYears[$year] : [], $decided[$fe->enrolment_id] ?? []) as $months) {
                $charges = LeaverCharges::awayCharges($fe->enrolment, $months['from'], $months['back'])->get();
                foreach (ChargeFactsReader::factsOf($charges) as $id => $facts) {
                    if (LeaverSettlement::away($id, $facts, $months['from'], $months['back']) !== null) {
                        $listed[] = [...$months, 'reissue_first' => LeaverCharges::reissueFirst($fe->enrolment, $months['back'])];

                        break;
                    }
                }
            }
            if ($listed !== []) {
                $away[$fe->id] = $listed;
            }
        }

        return $away;
    }

    /**
     * The students waiting to be settled (C13 review I2, ruled on the owner's behalf): those leavers() or away()
     * lists, whose charges a settlement is about to cancel in part, so they are sent no overdue reminder until it is
     * done. With $studentIds, only among those.
     *
     * @param  list<string>|null  $studentIds
     * @return list<string> student ids
     */
    public static function awaitingSettlement(?array $studentIds = null): array
    {
        $feeEnrolments = [...self::leavers($studentIds), ...array_map(strval(...), array_keys(self::away($studentIds)))];
        if ($feeEnrolments === []) {
            return [];
        }

        return array_values(array_unique(Enrolment::query()->whereIn('id', FeeEnrolment::query()->whereIn('id', $feeEnrolments)->select('enrolment_id'))
            ->get(['student_id'])->map(fn (Enrolment $enrolment): string => $enrolment->student_id)->all()));
    }

    /**
     * Charges priced for another class than their enrolment's, not dealt with.
     *
     * @return Builder<FeeCharge>
     */
    public static function classCorrections(): Builder
    {
        $cancelled = Outstanding::inForce()->where('fee_charge_adjustments.kind', AdjustmentKind::Cancellation)
            ->whereColumn('fee_charge_adjustments.fee_charge_id', 'fee_charges.id')->selectRaw('coalesce(sum(fee_charge_adjustments.amount), 0)');

        // Dealt with for the class now: the charge's latest record that stands (accepted or corrected, its request not
        // rejected) is for that class (re-review P2).
        $latest = '(select a.class_id from fee_class_acceptances a where a.fee_charge_id = fee_charges.id and (a.fee_adjustment_request_id is null or not exists (select 1 from fee_adjustment_requests r where r.id = a.fee_adjustment_request_id and r.status = ?)) order by a.id desc limit 1)';

        return FeeCharge::query()->pricedForAnotherClass()
            ->whereRaw("{$latest} is distinct from (select e.class_id from enrolments e where e.id = fee_charges.enrolment_id)", [AdjustmentRequestStatus::Rejected->value])
            ->whereNotExists(fn (QueryBuilder $request) => $request->selectRaw('1')->from('fee_adjustment_requests')
                ->whereColumn('fee_adjustment_requests.fee_charge_id', 'fee_charges.id')
                ->where('fee_adjustment_requests.status', AdjustmentRequestStatus::Submitted->value))
            ->where('fee_charges.amount', '>', $cancelled);
    }

    /**
     * The current year's active enrolments still on the default plan.
     *
     * @return Builder<Enrolment>
     */
    public static function defaultPlans(): Builder
    {
        return Enrolment::query()->where('status', EnrolmentStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))
            ->whereNotIn('id', FeeEnrolment::query()->whereNotNull('confirmed_by_user_id')->select('enrolment_id'));
    }

    /**
     * The students whose advance could be applied today, with what each holds, in student id order.
     *
     * @return array<string, Money>
     */
    public static function advance(): array
    {
        $holding = Outstanding::advancePerStudent();
        $open = $holding === [] ? [] : Outstanding::openCharges(array_map(strval(...), array_keys($holding)), app(SchoolClock::class)->today(), withOffers: false);
        $advance = [];
        foreach ($holding as $studentId => $held) {
            if (($open[(string) $studentId] ?? []) !== []) {
                $advance[(string) $studentId] = $held;
            }
        }
        ksort($advance);

        return $advance;
    }

    /**
     * The students the school's SMS cap stopped the latest reminder run at (review M5): the `skipped_cap` reminders of
     * that run's day, while the latest run of the school's month stopped at the cap; nothing once a later run did not
     * (the cap raised, or nobody owed a step), or before this month's first run.
     *
     * @return Builder<FeeReminder>
     */
    public static function capStopped(): Builder
    {
        $last = AuditEvent::query()->where('action', ReminderOutcome::RUN_AUDIT)
            ->where('after->as_of', '>=', app(SchoolClock::class)->today()->startOfMonth()->toDateString())
            ->orderByDesc('after->as_of')->orderByDesc('id')->first();
        $after = $last === null ? [] : ($last->after ?? []);
        $stopped = ($after['stopped_at_cap'] ?? false) === true && is_string($after['as_of'] ?? null);

        $skipped = FeeReminder::query()->where('fee_reminders.outcome', ReminderOutcome::SkippedCap);

        return $stopped ? $skipped->where('fee_reminders.reminder_date', $after['as_of']) : $skipped->whereRaw('false');
    }

    /**
     * How many rows each kind lists now (the accountant's home, C11 carry, C12): the lists as their tabs read them.
     * leavers() walks only the leavers with a charge past their leaving month (C11 simplify #1); index or narrow it if
     * a school's past leavers grow many.
     *
     * The lists a tab has read already may be given, so they are not read again (simplify #10).
     *
     * @param  list<string>|null  $leavers
     * @param  array<string, mixed>|null  $away
     * @param  array<string, mixed>|null  $readmitted
     * @param  array<string, Money>|null  $advance
     * @return array{leavers: int, away: int, readmitted: int, class: int, plan: int, advance: int, cap?: int} the kinds() listed
     */
    public static function counts(?array $leavers = null, ?array $away = null, ?array $readmitted = null, ?array $advance = null): array
    {
        return [
            'leavers' => count($leavers ?? self::leavers()),
            'away' => count($away ?? self::away()),
            'readmitted' => count($readmitted ?? self::readmitted()),
            'class' => self::classCorrections()->count(),
            'plan' => self::defaultPlans()->count(),
            'advance' => count($advance ?? self::advance()),
            ...(SmsSwitch::on() ? ['cap' => self::capStopped()->count()] : []),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\AcademicYearStatus;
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
 *   before it, the first month away (they stay cancelled, ReissueCancelledMonths);
 * - classCorrections(): charges priced from a schedule line for a class other than the enrolment's now (after
 *   ChangeClass, O9; FeeCharge::pricedForAnotherClass), not all cancelled, with no request waiting, not dealt with for
 *   that class (accepted or corrected: FeeClassAcceptance; a correction whose request was rejected is not);
 * - defaultPlans(): enrolments of the current year, active, still on the defaults (no fee enrolment yet, or one no
 *   one has confirmed: confirmed_by_user_id null);
 * - away(): fee enrolments (active, or left again: C12 review M4) re-admitted before being settled (C11 M6: no
 *   leaving day left, no settlement's mark), whose months away (LeaverCharges::aways(), every gap) are still charged and unpaid in part at least
 *   (LeaverSettlement::away()), with the day they left, the first month away and the month they came back (Settle
 *   the months away, SettleAwayMonths);
 * - advance(): students holding advance (refunds asked for not counted, C10b) with a charge issued by today still
 *   owed, with what they hold: ApplyAdvance would use it.
 *
 * The leaver kinds never read a once charge (per year, on admission: D21). A class correction lists any charge from
 * the schedule, a once charge priced by class included: its price is the class's too (ruling C11-R3). C13 adds
 * "reminders stopped by the SMS cap".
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
    ];

    /**
     * The fee enrolments of leavers with something to settle.
     *
     * @return list<string>
     */
    public static function leavers(): array
    {
        $candidates = FeeEnrolment::query()->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->where('status', EnrolmentStatus::Left)
            ->whereExists(fn (QueryBuilder $later) => $later->selectRaw('1')->from('fee_charges')
                ->whereColumn('fee_charges.enrolment_id', 'enrolments.id')
                ->whereIn('fee_charges.basis', [FeeBasis::Plan->value, FeeBasis::AdHoc->value])
                ->whereIn('fee_charges.source', [ChargeSource::Schedule->value, ChargeSource::AdHoc->value])
                ->whereRaw("fee_charges.covers_to >= date_trunc('month', enrolments.left_on) + interval '1 month'")))
            ->with('enrolment')->orderBy('id')->get();

        $ids = [];
        foreach ($candidates as $fe) {
            if (LeaverCharges::plan($fe->enrolment) !== []) {
                $ids[] = $fe->id;
            }
        }

        return $ids;
    }

    /**
     * The fee enrolments of returned students with months to re-issue: the month each came back, and the first month
     * away that stays cancelled (null when none).
     *
     * @return array<string, array{back: CarbonImmutable, away: CarbonImmutable|null}> fee enrolment id => months
     */
    public static function readmitted(): array
    {
        $candidates = FeeEnrolment::query()->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->where('status', EnrolmentStatus::Active))
            ->whereIn('enrolment_id', LeaverCharges::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')->select('fee_charges.enrolment_id'))
            ->with('enrolment.placements')->orderBy('id')->get();
        $marks = LeaverCharges::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->whereIn('fee_charges.enrolment_id', $candidates->pluck('enrolment_id'))
            ->selectRaw('fee_charges.enrolment_id, fee_charge_adjustments.leaving_from::text as leaving_from, coalesce(fee_charge_adjustments.leaving_to, fee_charges.covers_to)::text as reaches')
            ->toBase()->get();

        $months = [];
        foreach ($candidates as $fe) {
            $back = LeaverCharges::returnMonth($fe->enrolment->placements, LeaverCharges::leftOn($fe->enrolment_id));
            if ($back === null) {
                continue;
            }
            $first = null;
            foreach ($marks as $mark) {
                /** @var object{enrolment_id: string, leaving_from: string, reaches: string} $mark */
                if ($mark->enrolment_id === $fe->enrolment_id && $mark->reaches >= $back->toDateString()) {
                    $from = CarbonImmutable::parse($mark->leaving_from);
                    $first = $first === null || $from->lessThan($first) ? $from : $first;
                }
            }
            if ($first !== null) {
                $months[$fe->id] = ['back' => $back, 'away' => $first->lessThan($back) ? $first : null];
            }
        }

        return $months;
    }

    /**
     * The fee enrolments of students re-admitted before being settled with months away to cancel.
     *
     * @return array<string, list<array{left: CarbonImmutable, from: CarbonImmutable, back: CarbonImmutable}>> fee enrolment id => each gap with months to settle
     */
    public static function away(): array
    {
        $candidates = FeeEnrolment::query()->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->whereIn('status', [EnrolmentStatus::Active, EnrolmentStatus::Left])
            ->whereExists(fn (QueryBuilder $gap) => $gap->selectRaw('1')->from('enrolment_placements as p1')->join('enrolment_placements as p2', 'p2.enrolment_id', '=', 'p1.enrolment_id')
                ->whereColumn('p1.enrolment_id', 'enrolments.id')->whereRaw("p2.starts_on >= date_trunc('month', p1.ends_on) + interval '2 months'")))
            ->with('enrolment.placements')->orderBy('id')->get();

        $away = [];
        foreach ($candidates as $fe) {
            $listed = [];
            foreach (LeaverCharges::aways($fe->enrolment->placements) as $months) {
                $charges = LeaverCharges::awayCharges($fe->enrolment, $months['from'], $months['back'])->get();
                foreach (ChargeFactsReader::factsOf($charges) as $id => $facts) {
                    if (LeaverSettlement::away($id, $facts, $months['from'], $months['back']) !== null) {
                        $listed[] = $months;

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
        $open = $holding === [] ? [] : Outstanding::openCharges(array_map(strval(...), array_keys($holding)), app(SchoolClock::class)->today());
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
     * @return array{leavers: int, away: int, readmitted: int, class: int, plan: int, advance: int}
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
        ];
    }
}

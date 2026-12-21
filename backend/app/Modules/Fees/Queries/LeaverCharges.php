<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Calculation\LeaverCancellation;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Jobs\GenerateDuesJob;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A leaver's charges and a returning student's months (design 4.3, O13, O14), the one statement of each for the
 * Actions (SettleLeaver, ReissueCancelledMonths) and the Needs attention worklist (simplify C11 #6, #7):
 *
 * - toSettle(): what a settlement reads of an enrolment that left: its plan charges and its ad hoc charges with a
 *   cover (C9 M5), from the schedule or by hand (never a module's charge nor the opening balance; never a once charge,
 *   D21), covering a month after the month it is charged through, with no request waiting (that one waits for the
 *   principal);
 * - chargedThrough(), halfYears(): the day a leaver is charged through, the month they left in or the half-year
 *   (pilot plan F3.1, `fees.leaver.charged_through`), and the year's half-years it reads (R35);
 * - stillToBill(): what dues generation would still bill a leaver through their charged-through day (the deposit
 *   release screens, final review A, I3);
 * - plan(): the settlement as read now, for the worklist (SettleLeaver works it out again under its locks), from the
 *   charged-through day as SettleLeaver takes it;
 * - reissuable(): the settlement's cancellations in force (`leaving_from` set, review I3) on an enrolment's charges
 *   that reach the month of return or later (to `leaving_to`, or to the charge's last month): what a re-issue reverses;
 *   a re-issue's own cancellation of the months away ends before the return, so it is never offered again;
 * - returnMonth(): the month a student came back (review I1): the first month of the first placement after the last
 *   gap between one placement's end and the next one's start (a section change is contiguous: the next placement
 *   starts the day after the last ends). A return the day after leaving leaves no gap: then the current placement's
 *   first month. Only asked of an enrolment with a settlement's mark in force, which only a leaver's settlement
 *   writes, so it is a return either way (ruling C11-R5, replaced).
 * - gaps(), aways(), awayCharges(): a student re-admitted before being settled (C11 M6; ReadmitStudent clears
 *   `left_on`, and no mark was written): every gap between two placements (the day the one before ended is the day they left,
 *   the next one's first month the month they came back), the months away between (from the month after the one they
 *   are charged through as they left that day, D22 and pilot plan F3.2: the month they left in, or the end of the
 *   half-year that holds it, to the month before the return), and the charges a settlement
 *   reads (as toSettle()) covering any of them, but for one a re-issue dealt with for that return (owner decision D1).
 * - leavingDay(), leaving(), leftOrLeavingOn(): a leaving day recorded in advance (People's `leaving_on`, the
 *   accountant 2026-12-21) counts as the leaving day from the moment it is recorded: the student is billed, listed
 *   and settled as a leaver while still attending; stale() is a settlement made for such a day that was changed or
 *   cancelled since, which accounts undo (ReissueCancelledMonths::unsettle(), through SettleLeaver for a student who
 *   is still leaving and through the re-issue for one who stays).
 */
final class LeaverCharges
{
    /**
     * $enrolment's charges a settlement reads: those covering a month after the month it is charged through
     * ($through, or chargedThrough() when not given; pilot plan F3.1).
     *
     * @return Builder<FeeCharge>
     */
    public static function toSettle(Enrolment $enrolment, ?CarbonImmutable $through = null): Builder
    {
        $through ??= self::chargedThrough($enrolment) ?? CarbonImmutable::parse((string) self::leavingDay($enrolment)?->toDateString());
        $after = $through->startOfMonth()->addMonth();

        return self::settleable($enrolment)->where('covers_to', '>=', $after->toDateString());
    }

    /**
     * LeaverSettlement::chargedThrough() of an enrolment's leaving day $leftOn (a date column's day), null while it has none. $halfYears
     * gives the year's half-years and is called only under the half-year rule, the one that reads them.
     *
     * @param  Closure(): list<array{from: CarbonImmutable, to: CarbonImmutable}>  $halfYears
     */
    public static function throughOf(?CarbonInterface $leftOn, LeaverChargedThrough $rule, Closure $halfYears): ?CarbonImmutable
    {
        return $leftOn === null ? null
            : LeaverSettlement::chargedThrough(CarbonImmutable::parse($leftOn->toDateString()), $rule, $rule === LeaverChargedThrough::HalfYear ? $halfYears() : []);
    }

    /**
     * The day $enrolment's student is charged through (pilot plan F3.1): LeaverSettlement::chargedThrough() of its
     * leaving day under the school's `fees.leaver.charged_through`, with its year's half-years; null while it has no
     * leaving day. The setting and the periods are read once; under the month rule the periods are not read. With
     * $lock (SettleLeaver, under its locks: final review C, m50) the calendar rows are read FOR SHARE.
     */
    public static function chargedThrough(Enrolment $enrolment, bool $lock = false): ?CarbonImmutable
    {
        return self::throughOf(self::leavingDay($enrolment), self::rule(), fn (): array => self::halfYears($enrolment->academic_year_id, $lock));
    }

    /**
     * The day $enrolment's student left, or is leaving on: a left enrolment's leaving day, or an active one's leaving
     * day recorded in advance; null for any other (still here with no day, completed, void).
     */
    public static function leavingDay(Enrolment $enrolment): ?CarbonInterface
    {
        return match ($enrolment->status) {
            EnrolmentStatus::Left => $enrolment->left_on,
            EnrolmentStatus::Active => $enrolment->leaving_on,
            default => null,
        };
    }

    /**
     * Narrows $query (enrolments) to those leavingDay() answers for: left, or active with a leaving day in advance.
     * `coalesce(enrolments.left_on, enrolments.leaving_on)` is then that day in SQL (an active one has no left_on).
     *
     * @param  Builder<Enrolment>  $query
     * @return Builder<Enrolment>
     */
    public static function leaving(Builder $query): Builder
    {
        return $query->where(fn (Builder $either) => $either->where('enrolments.status', EnrolmentStatus::Left)
            ->orWhere(fn (Builder $ahead) => $ahead->where('enrolments.status', EnrolmentStatus::Active)->whereNotNull('enrolments.leaving_on')));
    }

    /**
     * Whether $enrolment's student left on $day or is leaving on it: it is the enrolment's leaving day, or one of its
     * placements ended on it (a leaver who came back). A settlement asked for any other day was for a leaving day in
     * advance that was changed or cancelled since.
     */
    public static function leftOrLeavingOn(Enrolment $enrolment, CarbonInterface $day): bool
    {
        return self::leavingDay($enrolment)?->toDateString() === $day->toDateString()
            || EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->whereDate('ends_on', $day->toDateString())->exists();
    }

    /**
     * The enrolments stale() answers for, in one read (whole-feature review M4: the lists ask it of every enrolment
     * ever settled otherwise): those with a settlement's cancellation in force, not a months-away one, that keeps a
     * day which is neither the enrolment's leaving day (leavingDay(): a left one's, or an active one's day in
     * advance) nor a day one of its placements ended on. An enrolment completed since is among them (review I2: the
     * months are still to be charged again).
     *
     * @return array<string, true> enrolment id => true
     */
    public static function staleEnrolments(): array
    {
        $ids = self::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->join('enrolments', 'enrolments.id', '=', 'fee_charges.enrolment_id')
            ->whereNotNull('fee_charge_adjustments.left_on')
            ->whereNull('fee_charge_adjustments.leaving_to')
            ->whereRaw("fee_charge_adjustments.left_on is distinct from (case enrolments.status when 'left' then enrolments.left_on when 'active' then enrolments.leaving_on end)")
            ->whereNotExists(fn (QueryBuilder $ended) => $ended->selectRaw('1')->from('enrolment_placements')
                ->whereColumn('enrolment_placements.enrolment_id', 'enrolments.id')
                ->whereColumn('enrolment_placements.ends_on', 'fee_charge_adjustments.left_on'))
            ->distinct()->toBase()->pluck('fee_charges.enrolment_id')->all();

        $stale = [];
        foreach ($ids as $id) {
            if (is_string($id)) {
                $stale[$id] = true;
            }
        }

        return $stale;
    }

    /**
     * The settlement's cancellations in force on $enrolment's charges that were made for a leaving day the student
     * neither left on nor is leaving on (leftOrLeavingOn(): a day recorded in advance and changed or cancelled
     * since), in the order written; not a returned student's months away, nor a mark that keeps no day. Their months
     * were cancelled for a leaving that did not happen: ReissueCancelledMonths::unsettle() reverses them.
     *
     * @return Collection<int, FeeChargeAdjustment>
     */
    public static function stale(Enrolment $enrolment): Collection
    {
        $marks = self::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->where('fee_charges.enrolment_id', $enrolment->id)
            ->whereNotNull('fee_charge_adjustments.left_on')
            ->whereNull('fee_charge_adjustments.leaving_to')
            ->orderBy('fee_charge_adjustments.id')
            ->select('fee_charge_adjustments.*')->get();
        $real = [];

        return $marks->reject(function (FeeChargeAdjustment $mark) use ($enrolment, &$real): bool {
            $day = $mark->left_on ?? throw new LogicException('A mark read whereNotNull(left_on) keeps its day.');

            return $real[$day->toDateString()] ??= self::leftOrLeavingOn($enrolment, $day);
        })->values();
    }

    /**
     * What is still to be billed to each of $studentIds who has left (final review A, I3): the charges dues generation
     * would still make for their left enrolments through the day each is charged through (DuesInputs::charges(), the
     * dues run's own calculation, so no second copy of the rule), less the concessions written with them; with the
     * latest charged-through day. Under the half-year rule a monthly payer who left in April is still billed May to
     * August as each falls due, so "owed now" alone says nothing of them. Students with nothing to bill left out. A
     * plain read for the deposit release screens, of the enrolments the nightly run still generates as of $today; it
     * blocks nothing.
     *
     * @param  list<string>  $studentIds
     * @return array<string, array{through: CarbonImmutable, amount: Money}>
     */
    public static function stillToBill(array $studentIds, CarbonImmutable $today): array
    {
        if ($studentIds === []) {
            return [];
        }
        // The nightly run's own scope (DuesScope, DAYS_AFTER), so nothing is promised that the run would never bill.
        $leavers = self::leaving(DuesScope::enrolments($today->subDays(GenerateDuesJob::DAYS_AFTER)->toDateString()))
            ->whereIn('student_id', $studentIds)
            ->with('academicYear')->orderBy('id')->get();
        if ($leavers->isEmpty()) {
            return [];
        }
        $context = new DuesContext;
        $inputs = DuesInputs::forMany($leavers, $context);
        $still = [];
        foreach ($leavers as $enrolment) {
            $through = self::throughOf(self::leavingDay($enrolment), $context->leaverRule(), fn (): array => LeaverSettlement::halfYears($context->calendar($enrolment->academic_year_id)))
                ?? throw new LogicException('A leaver read by leaving() has a leaving day.');
            $amount = Money::sum(array_map(fn (ExpectedCharge $charge): Money => $charge->amount->minus($charge->concessionTotal()),
                ($inputs[$enrolment->id] ?? null)?->charges($through) ?? []));
            if ($amount->isPositive()) {
                $before = $still[$enrolment->student_id] ?? null;
                $still[$enrolment->student_id] = ['through' => $before === null ? $through : max($before['through'], $through), 'amount' => $amount->plus($before['amount'] ?? Money::zero())];
            }
        }

        return $still;
    }

    /**
     * "Still to be billed through August 2026: Nu. 50,000.00" for $studentId, or null when stillToBill() has nothing
     * for them: the one wording on the release form and the principal's row.
     *
     * @param  array<string, array{through: CarbonImmutable, amount: Money}>  $still  stillToBill()'s answer
     */
    public static function stillToBillText(array $still, string $studentId): ?string
    {
        $one = $still[$studentId] ?? null;

        return $one === null ? null : (string) __('fees.deposit.still_to_bill', ['month' => MonthLabels::month($one['through']), 'amount' => $one['amount']->format()]);
    }

    /** The school's leaver rule, `fees.leaver.charged_through` (pilot plan F3.1). */
    public static function rule(): LeaverChargedThrough
    {
        return LeaverChargedThrough::current();
    }

    /**
     * The half-years of the academic year $academicYearId: its half-yearly calendar rows as periods (R35).
     *
     * @return list<array{from: CarbonImmutable, to: CarbonImmutable}>
     */
    public static function halfYears(string $academicYearId, bool $lock = false): array
    {
        return LeaverSettlement::halfYears(DuesContext::calendarRows($academicYearId, $lock));
    }

    /**
     * What a settlement reads of $enrolment's charges (simplify C12 #7): its plan charges and its ad hoc charges with a
     * cover, from the schedule or by hand, none with a request waiting, in the order of their months.
     *
     * @return Builder<FeeCharge>
     */
    private static function settleable(Enrolment $enrolment): Builder
    {
        return FeeCharge::query()->where('enrolment_id', $enrolment->id)
            ->whereIn('basis', [FeeBasis::Plan, FeeBasis::AdHoc])
            ->whereIn('source', [ChargeSource::Schedule, ChargeSource::AdHoc])
            ->whereNotExists(fn (QueryBuilder $request) => $request->selectRaw('1')->from('fee_adjustment_requests')
                ->whereColumn('fee_adjustment_requests.fee_charge_id', 'fee_charges.id')
                ->where('fee_adjustment_requests.status', AdjustmentRequestStatus::Submitted->value))
            ->orderBy('covers_from')->orderBy('id');
    }

    /** @return list<LeaverCancellation> what a settlement of $enrolment would write, charged through $through (chargedThrough() when not given) */
    public static function plan(Enrolment $enrolment, ?CarbonImmutable $through = null): array
    {
        if (self::leavingDay($enrolment) === null) {
            return [];
        }
        $through ??= self::chargedThrough($enrolment) ?? throw new LogicException('A leaving day gives a charged-through day.');
        $facts = [];
        foreach (self::toSettle($enrolment, $through)->get() as $charge) {
            $facts[$charge->id] = ChargeFactsReader::facts($charge);
        }

        return LeaverSettlement::for($through, $facts);
    }

    /**
     * The latest day the student left, as the settlement's marks in force on $enrolmentId's charges keep it (null when
     * none keeps it).
     */
    public static function leftOn(string $enrolmentId): ?CarbonImmutable
    {
        $day = self::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->where('fee_charges.enrolment_id', $enrolmentId)->max('fee_charge_adjustments.left_on');

        return is_string($day) ? CarbonImmutable::parse(substr($day, 0, 10)) : null;
    }

    /** @return Builder<FeeChargeAdjustment> */
    public static function reissuable(string $enrolmentId, CarbonImmutable $back): Builder
    {
        return self::marks()->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')
            ->where('fee_charges.enrolment_id', $enrolmentId)
            ->whereRaw('coalesce(fee_charge_adjustments.leaving_to, fee_charges.covers_to) >= ?', [$back->toDateString()])
            ->select('fee_charge_adjustments.*');
    }

    /**
     * Whether the return in $back still has a settlement's marks to re-issue (phase review I1): $enrolment is back
     * (active: only then can a re-issue run, wave F2) and a settlement made when the student left before it (`left_on`
     * before $back) has marks reaching $back or later (reissuable()). Settle the months away waits for that re-issue,
     * which reverses them and records what it dealt with. For a student who left again first, it does not wait: no
     * re-issue can run, and money paid and released is counted as paid anyway (fees F1), so nothing becomes credit.
     */
    public static function reissueFirst(Enrolment $enrolment, CarbonImmutable $back): bool
    {
        return $enrolment->status === EnrolmentStatus::Active
            && self::reissuable($enrolment->id, $back)->where('fee_charge_adjustments.left_on', '<', $back->toDateString())->exists();
    }

    /**
     * The settlement's cancellations in force (`leaving_from` set).
     *
     * @return Builder<FeeChargeAdjustment>
     */
    public static function marks(): Builder
    {
        return Outstanding::inForce()->where('fee_charge_adjustments.kind', AdjustmentKind::Cancellation)->whereNotNull('fee_charge_adjustments.leaving_from');
    }

    /**
     * The month the student came back: with the day they left ($leftOn, the settlement's mark keeps it: re-review N10),
     * the first placement that starts after it; without (marks written before it was kept), the gap rule.
     *
     * @param  Collection<int, EnrolmentPlacement>  $placements  one enrolment's
     */
    public static function returnMonth(Collection $placements, ?CarbonImmutable $leftOn = null): ?CarbonImmutable
    {
        $sorted = $placements->sortBy(fn (EnrolmentPlacement $placement): string => $placement->starts_on->toDateString())->values();
        if ($leftOn !== null) {
            $after = $sorted->first(fn (EnrolmentPlacement $placement): bool => $placement->starts_on->toDateString() > $leftOn->toDateString());

            return $after === null ? null : CalendarDay::of(CarbonImmutable::parse($after->starts_on->toDateString()))->startOfMonth();
        }
        $gaps = self::gaps($placements);
        $back = $gaps === [] ? null : $gaps[count($gaps) - 1][1];
        $back ??= $sorted->first(fn (EnrolmentPlacement $placement): bool => $placement->ends_on === null);

        return $back === null ? null : CalendarDay::of(CarbonImmutable::parse($back->starts_on->toDateString()))->startOfMonth();
    }

    /**
     * Every gap between $placements (one enrolment's), in order: the placement before it and the one after, a gap
     * being a next placement that starts later than the day after the one before ended (a section change is
     * contiguous). Simplify C12 #7: the one statement of a gap for returnMonth() and aways().
     *
     * @param  Collection<int, EnrolmentPlacement>  $placements
     * @return list<array{EnrolmentPlacement, EnrolmentPlacement}>
     */
    public static function gaps(Collection $placements): array
    {
        $sorted = $placements->sortBy(fn (EnrolmentPlacement $placement): string => $placement->starts_on->toDateString())->values();
        $gaps = [];
        foreach ($sorted as $index => $placement) {
            $before = $sorted->get($index - 1);
            if ($before instanceof EnrolmentPlacement && $before->ends_on !== null && $placement->starts_on->toDateString() > $before->ends_on->copy()->addDay()->toDateString()) {
                $gaps[] = [$before, $placement];
            }
        }

        return $gaps;
    }

    /**
     * The months a returned student was away (C11 M6), for every gap between their placements (C12 review M4: a student
     * who came back and left again has an earlier gap): the day they left (`left`), the first month away (`from`, the
     * month after the one they are charged through as they left that day: under $rule the month they left in, or the
     * half-year that holds it in $halfYears, pilot plan F3.2) and the month they came back (`back`); a gap with no
     * month between those two (a return inside the month, or inside the half-year they left in) is left out. A leaving
     * day already settled under the other rule keeps the first month away it was settled from, whatever the rule says
     * now (F3.2 review I1, ruling R213): its mark ($decided, decided()) is honoured only when it is exactly the other
     * rule's first month away. A mark at any other month (a settlement that kept months paid, or one whose first months
     * were never cancelled) says nothing about the rule, so today's rule stands (Z1).
     *
     * @param  Collection<int, EnrolmentPlacement>  $placements  one enrolment's
     * @param  list<array{from: CarbonImmutable, to: CarbonImmutable}>  $halfYears  that enrolment's year's (halfYears()),
     *                                                                              needed under the half-year rule or with a mark
     * @param  array<string, CarbonImmutable>  $decided  leaving day => the first month away a settlement took (decided())
     * @return list<array{left: CarbonImmutable, from: CarbonImmutable, back: CarbonImmutable}>
     */
    public static function aways(Collection $placements, LeaverChargedThrough $rule, array $halfYears, array $decided = []): array
    {
        $aways = [];
        foreach (self::gaps($placements) as [$before, $after]) {
            $left = CalendarDay::of(CarbonImmutable::parse((string) $before->ends_on?->toDateString()));
            $firstAway = fn (LeaverChargedThrough $under): CarbonImmutable => LeaverSettlement::chargedThrough($left, $under, $halfYears)->startOfMonth()->addMonth();
            $from = $firstAway($rule);
            $mark = $decided[$left->toDateString()] ?? null;
            $other = $rule === LeaverChargedThrough::HalfYear ? LeaverChargedThrough::Month : LeaverChargedThrough::HalfYear;
            if ($mark !== null && $mark->equalTo($firstAway($other))) {
                $from = $mark;
            }
            $back = CalendarDay::of(CarbonImmutable::parse($after->starts_on->toDateString()))->startOfMonth();
            if ($from->lessThan($back)) {
                $aways[] = ['left' => $left, 'from' => $from, 'back' => $back];
            }
        }

        return $aways;
    }

    /**
     * aways() of $enrolment's $placements under the school's rule, its year's half-years read only under the
     * half-year rule or for a gap already settled, and only when there is a gap. With $lock (a settlement, under the
     * student's and fee enrolments' locks: final review C, m50, m55) the calendar rows are read FOR SHARE, as the dues
     * run reads them.
     *
     * @param  Collection<int, EnrolmentPlacement>  $placements  $enrolment's
     * @return list<array{left: CarbonImmutable, from: CarbonImmutable, back: CarbonImmutable}>
     */
    public static function awaysOf(Enrolment $enrolment, Collection $placements, bool $lock = false): array
    {
        if (self::gaps($placements) === []) {
            return [];
        }
        $rule = self::rule();
        $decided = self::decided([$enrolment->id])[$enrolment->id] ?? [];

        return self::aways($placements, $rule, $rule === LeaverChargedThrough::HalfYear || $decided !== [] ? self::halfYears($enrolment->academic_year_id, $lock) : [], $decided);
    }

    /**
     * For each of $enrolmentIds, by leaving day, the first month away a settlement already took for it (F3.2 review I1,
     * ruling R213): the earliest `leaving_from` a leaver's settlement or a months-away settlement wrote with that
     * `left_on`, on its cancellations (those a re-issue later reversed included: the return undid them, not the rule)
     * and on its requests to the principal, whatever became of them (one refused or still waiting keeps its month in
     * the gap: Z1), but a request only for a leaving day that has a cancellation written as well (final review C, A1:
     * a refused or waiting request alone settled nothing). So a change of `fees.leaver.charged_through` never reopens months a settlement charged or
     * cancelled under the rule then, and a month the principal refused to cancel is offered again.
     *
     * @param  list<string>  $enrolmentIds
     * @return array<string, array<string, CarbonImmutable>> enrolment id => leaving day => first month away
     */
    public static function decided(array $enrolmentIds): array
    {
        if ($enrolmentIds === []) {
            return [];
        }
        $marks = fn (string $table): QueryBuilder => DB::table("{$table} as m")->join('fee_charges', 'fee_charges.id', '=', 'm.fee_charge_id')
            ->whereIn('fee_charges.enrolment_id', $enrolmentIds)->where('m.kind', AdjustmentKind::Cancellation->value)
            ->whereNotNull('m.leaving_from')->whereNotNull('m.left_on')->groupBy('fee_charges.enrolment_id', 'm.left_on')
            ->selectRaw('fee_charges.enrolment_id, m.left_on::text as left_on, min(m.leaving_from)::text as leaving_from');
        $written = $marks('fee_charge_adjustments')->whereNull('m.reverses_adjustment_id')->get();
        // A request counts only beside a cancellation written for the same leaving day (final review C, A1): a refused
        // or waiting request alone settled nothing, so it never pins a gap to the rule it was asked under.
        $settled = [];
        foreach ($written as $row) {
            /** @var object{enrolment_id: string, left_on: string, leaving_from: string} $row */
            $settled[$row->enrolment_id.'|'.$row->left_on] = true;
        }
        $rows = $written->concat($marks('fee_adjustment_requests')->get()->filter(function (object $row) use ($settled): bool {
            /** @var object{enrolment_id: string, left_on: string, leaving_from: string} $row */
            return isset($settled[$row->enrolment_id.'|'.$row->left_on]);
        }));
        $decided = [];
        foreach ($rows as $row) {
            /** @var object{enrolment_id: string, left_on: string, leaving_from: string} $row */
            $from = CarbonImmutable::parse($row->leaving_from);
            $known = $decided[$row->enrolment_id][$row->left_on] ?? null;
            $decided[$row->enrolment_id][$row->left_on] = $known === null ? $from : $known->min($from);
        }

        return $decided;
    }

    /**
     * The charges of $enrolment a settlement reads (settleable()) covering any month from $from to the month before
     * $back, but for one a re-issue dealt with for the return in $back (FeeChargeReissue, owner decision D1, option C:
     * the family owes what it owed before the return, even where the re-issue cancelled nothing; D1 review I1).
     *
     * @return Builder<FeeCharge>
     */
    public static function awayCharges(Enrolment $enrolment, CarbonImmutable $from, CarbonImmutable $back): Builder
    {
        return self::settleable($enrolment)->where('covers_to', '>=', $from->toDateString())->where('covers_from', '<', $back->toDateString())
            ->whereNotExists(fn (QueryBuilder $reissue) => $reissue->selectRaw('1')->from('fee_charge_reissues')
                ->whereColumn('fee_charge_reissues.fee_charge_id', 'fee_charges.id')
                ->where('fee_charge_reissues.back_month', $back->toDateString()));
    }
}

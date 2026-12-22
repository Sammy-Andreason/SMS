<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Calculation\ExpectedCharges;
use App\Modules\Fees\Calculation\Input\AssignedHead;
use App\Modules\Fees\Calculation\Input\EnrolmentFacts;
use App\Modules\Fees\Calculation\Input\ExistingCharge;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\FeeEnrolmentFacts;
use App\Modules\Fees\Calculation\Input\FeesStart;
use App\Modules\Fees\Calculation\Input\HeadFacts;
use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use App\Modules\Fees\Calculation\Input\PlanFrom;
use App\Modules\Fees\Calculation\LeaverSettlement;
use App\Modules\Fees\Calculation\PriceBook;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Support\FeeEnrolmentMonths;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Money\RoundingMode;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use LogicException;

/**
 * What dues generation reads for an enrolment (design 3.7, step 3), as ExpectedCharges takes it: the enrolment's
 * facts, its fee side, plan history, own heads and approved concessions (C6), the school's live heads, the year's
 * published prices and fee calendar, the charges that already exist, and the school's fee settings. The year and school parts come from the
 * run's DuesContext; the per-enrolment parts are read for many enrolments at once (forMany: the nightly job's
 * shortcut and the close check, a plain read; an enrolment with no fee enrolment yet on the defaults
 * EnsureFeeEnrolment would make). GenerateDues reads one again under its locks (read: the calendar FOR SHARE, the
 * start month afresh) before it writes.
 *
 * The charges that exist (ruling C5a M3): every charge of the enrolment, whatever its source, and every charge of
 * the student under a head charged on admission, whatever its enrolment; a charge of a once head stands for it.
 * Not the student's other enrolments' charges, so another year's once-a-year fee never stops this year's.
 */
final readonly class DuesInputs
{
    /**
     * @param  list<PlanFrom>  $plans
     * @param  list<AssignedHead>  $assigned
     * @param  array<string, FeeHead>  $heads  the live heads, by id, in the school's order
     * @param  list<InstalmentFacts>  $calendar
     * @param  list<ExistingCharge>  $existing
     * @param  array<string, FeeConcession>  $concessions  the approved ones (ended ones too), by id, in the order applied
     */
    private function __construct(
        public EnrolmentFacts $enrolment,
        public FeeEnrolmentFacts $fees,
        public array $plans,
        public array $assigned,
        public array $heads,
        public PriceBook $prices,
        public array $calendar,
        public array $existing,
        public FeesStart $start,
        public RoundingMode $rounding,
        public array $concessions,
        public bool $onDefaults = false,
    ) {}

    /**
     * Whether these are the defaults of an enrolment with no fee enrolment yet whose default plan has no row in the
     * year's calendar (pilot plan R41): EnsureFeeEnrolment refuses to make it, so generation is asked to try, and its
     * refusal is counted, rather than charges() finding nothing to make and nothing said.
     */
    public function defaultPlanNotInCalendar(): bool
    {
        $plan = $this->plans[0]->plan ?? null;

        return $this->onDefaults && ! array_any($this->calendar, fn (InstalmentFacts $row): bool => $row->plan === $plan);
    }

    /**
     * The inputs of each of $enrolments (their academic years loaded), by enrolment id: from its fee enrolment, or,
     * with none yet, from the defaults EnsureFeeEnrolment would make (null when its year has no fee calendar yet).
     * All null before fees are started. A plain read.
     *
     * @param  Collection<int, Enrolment>  $enrolments
     * @return array<string, self|null>
     */
    public static function forMany(Collection $enrolments, DuesContext $context): array
    {
        $fees = [];
        foreach (FeeEnrolment::query()->whereIn('enrolment_id', $enrolments->modelKeys())->get() as $fe) {
            $fees[$fe->enrolment_id] = $fe;
        }

        return self::build($enrolments, $fees, $context, null, $context->startMonth());
    }

    /**
     * The inputs of $enrolment's fee enrolment $fees, read under GenerateDues' locks: the year's calendar rows FOR
     * SHARE until the transaction ends (so none moves before its charge points at it), and the start month as
     * committed now. $replaced: charges cancelled in full in this transaction whose months are to be charged again
     * (MoveToYearlyPlan, review I1); they are left out of the charges that exist.
     *
     * @param  list<string>  $replaced
     */
    public static function read(Enrolment $enrolment, FeeEnrolment $fees, DuesContext $context, array $replaced = []): self
    {
        $start = app(Settings::class)->fresh(FeesStartState::START_MONTH)->dateOrNull(FeesStartState::START_MONTH);

        return self::build(new Collection([$enrolment]), [$enrolment->id => $fees], $context, DuesContext::calendarRows($enrolment->academic_year_id, lock: true), $start, $replaced)[$enrolment->id]
            ?? throw new LogicException('A fee enrolment exists, so fees are started.');
    }

    /**
     * The charges that should exist and do not, as of $asOf (a calendar day of the school).
     *
     * @return list<ExpectedCharge>
     */
    public function charges(CarbonImmutable $asOf): array
    {
        return $this->expected($asOf, $this->existing);
    }

    /**
     * What generation would charge as of $asOf were nothing charged yet: each charge priced as it would be now (a
     * class correction's new price, C11 fix round 1, CorrectClassPrice).
     *
     * @return list<ExpectedCharge>
     */
    public function pricedAfresh(CarbonImmutable $asOf): array
    {
        return $this->expected($asOf, []);
    }

    /**
     * pricedAfresh() for $headId's months from $from to $to only (a plan head's charge's cover; re-review R1): the
     * head's charges that would be made in that cover, in month order, in its own runs, split where the price or the
     * rate changes inside it, whatever the class's prices do outside it. Every other month of the head is taken as
     * charged already (outside()), which is how generation leaves a month out.
     *
     * @return list<ExpectedCharge>
     */
    public function pricedAfreshWithin(CarbonImmutable $asOf, string $headId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $parts = array_values(array_filter($this->expected($asOf, self::outside($headId, $from, $to)), fn (ExpectedCharge $expected): bool => $expected->headId === $headId));
        usort($parts, fn (ExpectedCharge $a, ExpectedCharge $b): int => $a->coversFrom <=> $b->coversFrom);

        return $parts;
    }

    /**
     * Two stand-in charges of $headId covering every month before $from (from the first day of year 1) and every
     * month after $to (open-ended), so generation charges the head in $from to $to only.
     *
     * @return list<ExistingCharge>
     */
    private static function outside(string $headId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [new ExistingCharge($headId, CarbonImmutable::create(1, 1, 1), $from->subDay()), new ExistingCharge($headId, $to->addDay(), null)];
    }

    /**
     * @param  list<ExistingCharge>  $existing
     * @return list<ExpectedCharge>
     */
    private function expected(CarbonImmutable $asOf, array $existing): array
    {
        $heads = array_values(array_map(fn (FeeHead $head): HeadFacts => new HeadFacts($head->id, $head->basis, $head->applies_to), $this->heads));

        $concessions = array_values(array_map(fn (FeeConcession $row): FeeConcessionFacts => new FeeConcessionFacts(
            $row->id, $row->fee_head_id, $row->method, $row->rate, $row->amount, $row->from_month, $row->to_month,
        ), $this->concessions));

        return ExpectedCharges::for($this->enrolment, $this->fees, $this->plans, $this->assigned, $heads, $this->prices, $this->calendar, $existing, $this->start, $asOf, $this->rounding, $concessions);
    }

    /**
     * @param  Collection<int, Enrolment>  $enrolments
     * @param  array<string, FeeEnrolment>  $fees  by enrolment id
     * @param  list<InstalmentFacts>|null  $calendar  the one enrolment's calendar as read under the lock, or null for the context's
     * @param  list<string>  $replaced  charges left out of those that exist (read())
     * @return array<string, self|null>
     */
    private static function build(Collection $enrolments, array $fees, DuesContext $context, ?array $calendar, ?CarbonImmutable $start, array $replaced = []): array
    {
        if ($start === null) {
            $none = [];
            foreach ($enrolments as $enrolment) {
                $none[$enrolment->id] = null;
            }

            return $none;
        }
        $feeIds = array_map(fn (FeeEnrolment $fe): string => $fe->id, array_values($fees));
        $plans = FeeEnrolmentPlan::query()->whereIn('fee_enrolment_id', $feeIds)->orderBy('effective_from')->get()->groupBy('fee_enrolment_id');
        $assigned = FeeEnrolmentHead::query()->whereIn('fee_enrolment_id', $feeIds)->get()->groupBy('fee_enrolment_id');
        // Approved, and so ended ones too, for the months they were in force (D13), oldest start first.
        $concessions = FeeConcession::query()->whereIn('fee_enrolment_id', $feeIds)->where('decision', ApprovalDecision::Approved)
            ->orderBy('from_month')->orderBy('id')->get()->groupBy('fee_enrolment_id');
        $existing = self::existing($enrolments, $replaced);
        $first = self::firstEnrolments($enrolments, $context);
        $feesStart = new FeesStart($start, $context->lateIssueDueDays());

        $inputs = [];
        foreach ($enrolments as $enrolment) {
            $fe = $fees[$enrolment->id] ?? null;
            $approved = [];
            if ($fe !== null) {
                $facts = new FeeEnrolmentFacts($fe->billing_from, $fe->billing_to, $fe->period_kind);
                $planRows = array_values(($plans[$fe->id] ?? new Collection)->map(fn (FeeEnrolmentPlan $row): PlanFrom => new PlanFrom($row->plan, $row->effective_from))->all());
                $heads = array_values(($assigned[$fe->id] ?? new Collection)->map(fn (FeeEnrolmentHead $row): AssignedHead => new AssignedHead($row->fee_head_id, $row->from_month, $row->to_month))->all());
                foreach ($concessions[$fe->id] ?? [] as $concession) {
                    $approved[$concession->id] = $concession;
                }
            } else {
                $feeMonths = $context->feeMonths($enrolment->academicYear);
                if ($feeMonths === []) {
                    $inputs[$enrolment->id] = null;

                    continue;
                }
                $period = FeeEnrolmentMonths::of($enrolment, $feeMonths, $start)->defaultPeriod();
                $facts = new FeeEnrolmentFacts($period['from'], $period['to'], $period['kind']);
                $planRows = [new PlanFrom($context->defaultPlan(), $period['from'])];
                $heads = [];
            }

            $yearCalendar = $calendar ?? $context->calendar($enrolment->academic_year_id);
            $inputs[$enrolment->id] = new self(
                self::facts($enrolment, $first[$enrolment->id] ?? true, $context->leaverRule(), $yearCalendar,
                    $context->offerLastDay(CarbonImmutable::parse($enrolment->academicYear->starts_on->toDateString()))),
                $facts,
                $planRows,
                $heads,
                $context->heads(),
                $context->prices($enrolment->academic_year_id),
                $yearCalendar,
                $existing[$enrolment->id] ?? [],
                $feesStart,
                $context->rounding(),
                $approved,
                $fe === null,
            );
        }

        return $inputs;
    }

    /**
     * The existing charges of each enrolment: its own, and its student's under a head charged on admission.
     *
     * @param  Collection<int, Enrolment>  $enrolments
     * @param  list<string>  $replaced  charge ids left out
     * @return array<string, list<ExistingCharge>>
     */
    private static function existing(Collection $enrolments, array $replaced): array
    {
        $studentIds = array_values(array_unique($enrolments->map(fn (Enrolment $enrolment): string => $enrolment->student_id)->all()));
        $admissionHeads = FeeHead::query()->where('basis', FeeBasis::OnceOnAdmission)->select('id');
        $charges = FeeCharge::query()
            ->where(fn (Builder $query) => $query->whereIn('enrolment_id', $enrolments->modelKeys())
                ->orWhere(fn (Builder $query) => $query->whereIn('student_id', $studentIds)->whereIn('fee_head_id', $admissionHeads)))
            ->whereNotIn('id', $replaced)
            ->with('head:id,basis')
            ->get(['id', 'enrolment_id', 'student_id', 'fee_head_id', 'covers_from', 'covers_to']);

        $own = $charges->groupBy('enrolment_id');
        $admission = $charges->filter(fn (FeeCharge $charge): bool => $charge->head->basis === FeeBasis::OnceOnAdmission)->groupBy('student_id');
        $existing = [];
        foreach ($enrolments as $enrolment) {
            $theirs = ($own[$enrolment->id] ?? new Collection)->concat(($admission[$enrolment->student_id] ?? new Collection)->where('enrolment_id', '!=', $enrolment->id));
            $existing[$enrolment->id] = array_values($theirs->map(fn (FeeCharge $charge): ExistingCharge => new ExistingCharge($charge->fee_head_id, $charge->covers_from, $charge->covers_to))->all());
        }

        return $existing;
    }

    /**
     * Whether each enrolment is its student's first at the school (no earlier year's enrolment that is not void);
     * read only when a live head is charged on admission, the one rule it decides (D10).
     *
     * @param  Collection<int, Enrolment>  $enrolments
     * @return array<string, bool>
     */
    private static function firstEnrolments(Collection $enrolments, DuesContext $context): array
    {
        if (! $context->hasAdmissionHead()) {
            return [];
        }

        $all = Enrolment::query()->whereIn('student_id', $enrolments->pluck('student_id')->all())
            ->where('status', '!=', EnrolmentStatus::Void)->with('academicYear:id,starts_on')->get(['id', 'student_id', 'academic_year_id']);
        $first = [];
        foreach ($enrolments as $enrolment) {
            $starts = $enrolment->academicYear->starts_on->toDateString();
            $first[$enrolment->id] = ! $all->contains(fn (Enrolment $other): bool => $other->student_id === $enrolment->student_id
                && $other->id !== $enrolment->id && $other->academicYear->starts_on->toDateString() < $starts);
        }

        return $first;
    }

    /**
     * The enrolment's facts, its leaving day given as the day it is charged through (pilot plan F3.1, N12, R34): under
     * the half-year rule generation keeps issuing a leaver's instalments, every plan head, through the half-year they
     * left in, the half-years read from $calendar (the year's rows as this run reads them). $offerLastDay: the
     * school's fixed last day to earn a discount in the enrolment's year, if it has one.
     *
     * @param  list<InstalmentFacts>  $calendar
     */
    private static function facts(Enrolment $enrolment, bool $isFirst, LeaverChargedThrough $rule, array $calendar, ?CarbonImmutable $offerLastDay): EnrolmentFacts
    {
        return new EnrolmentFacts(
            $enrolment->status,
            CarbonImmutable::parse($enrolment->joined_on->toDateString()),
            LeaverCharges::throughOf(LeaverCharges::leavingDay($enrolment), $rule, fn (): array => LeaverSettlement::halfYears($calendar)),
            $enrolment->class_id,
            $isFirst,
            $offerLastDay,
        );
    }
}

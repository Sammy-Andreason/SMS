<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Calculation\ExpectedCharges;
use App\Modules\Fees\Calculation\Input\AssignedHead;
use App\Modules\Fees\Calculation\Input\EnrolmentFacts;
use App\Modules\Fees\Calculation\Input\ExistingCharge;
use App\Modules\Fees\Calculation\Input\FeeEnrolmentFacts;
use App\Modules\Fees\Calculation\Input\FeesStart;
use App\Modules\Fees\Calculation\Input\HeadFacts;
use App\Modules\Fees\Calculation\Input\InstalmentFacts;
use App\Modules\Fees\Calculation\Input\PlanFrom;
use App\Modules\Fees\Calculation\PriceBook;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\FeeEnrolmentMonths;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\Fees\Support\SchedulePrices;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Money\RoundingMode;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * What dues generation reads for one enrolment (design 3.7, step 3), as ExpectedCharges takes it: the enrolment's
 * facts, its fee side, plan history and own heads, the school's live heads, the year's published prices and fee
 * calendar, the charges that already exist, and the school's fee settings. GenerateDues reads it under its locks
 * (the calendar rows FOR SHARE, $lock); FeesCloseChecks reads it plainly, and for an enrolment with no fee
 * enrolment yet takes the defaults EnsureFeeEnrolment would make (forDefaults).
 *
 * The charges that exist (ruling C5a M3): every charge of this enrolment, whatever its source, and every charge of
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
    ) {}

    /**
     * The inputs of $enrolment's fee enrolment $fees. With $lock, the year's calendar rows are held FOR SHARE until
     * the transaction ends (GenerateDues), so none moves before its charge points at it.
     */
    public static function read(Enrolment $enrolment, FeeEnrolment $fees, bool $lock = false): self
    {
        $plans = array_values(FeeEnrolmentPlan::query()->where('fee_enrolment_id', $fees->id)->orderBy('effective_from')->get()
            ->map(fn (FeeEnrolmentPlan $row): PlanFrom => new PlanFrom($row->plan, $row->effective_from))->all());
        $assigned = array_values(FeeEnrolmentHead::query()->where('fee_enrolment_id', $fees->id)->get()
            ->map(fn (FeeEnrolmentHead $row): AssignedHead => new AssignedHead($row->fee_head_id, $row->from_month, $row->to_month))->all());

        return self::make($enrolment, new FeeEnrolmentFacts($fees->billing_from, $fees->billing_to, $fees->period_kind), $plans, $assigned, $lock);
    }

    /**
     * The inputs of $enrolment with the fee enrolment EnsureFeeEnrolment would make for it (its default billing
     * period, on the default plan from its first month), or null when its year has no fee calendar yet or fees are
     * not started. Reads only.
     */
    public static function forDefaults(Enrolment $enrolment): ?self
    {
        $feeMonths = FeeMonths::forYear($enrolment->academicYear);
        $start = app(Settings::class)->dateOrNull(FeesStartState::START_MONTH);
        if ($feeMonths === [] || $start === null) {
            return null;
        }
        $period = FeeEnrolmentMonths::of($enrolment, $feeMonths, $start)->defaultPeriod();
        $plan = new PlanFrom(FeePlan::from(app(Settings::class)->string('fees.default_plan')), $period['from']);

        return self::make($enrolment, new FeeEnrolmentFacts($period['from'], $period['to'], $period['kind']), [$plan], [], false);
    }

    /**
     * The charges that should exist and do not, as of $asOf (a calendar day of the school).
     *
     * @return list<ExpectedCharge>
     */
    public function charges(CarbonImmutable $asOf, ?CarbonImmutable $earliestOpenDate): array
    {
        $heads = array_values(array_map(fn (FeeHead $head): HeadFacts => new HeadFacts($head->id, $head->basis, $head->applies_to), $this->heads));

        return ExpectedCharges::for($this->enrolment, $this->fees, $this->plans, $this->assigned, $heads, $this->prices, $this->calendar, $this->existing, $this->start, $asOf, $earliestOpenDate, $this->rounding);
    }

    /** The calendar row $instalmentId of the inputs. */
    public function instalment(string $instalmentId): InstalmentFacts
    {
        foreach ($this->calendar as $row) {
            if ($row->id === $instalmentId) {
                return $row;
            }
        }

        throw new LogicException("No calendar row {$instalmentId} in the inputs.");
    }

    /**
     * @param  list<PlanFrom>  $plans
     * @param  list<AssignedHead>  $assigned
     */
    private static function make(Enrolment $enrolment, FeeEnrolmentFacts $fees, array $plans, array $assigned, bool $lock): self
    {
        $settings = app(Settings::class);
        $start = $settings->fresh(FeesStartState::START_MONTH)->dateOrNull(FeesStartState::START_MONTH) ?? throw new LogicException('Fees are not started, so nothing is generated.');

        $calendar = array_values(FeePlanInstalment::query()->where('academic_year_id', $enrolment->academic_year_id)->orderBy('plan')->orderBy('seq')
            ->when($lock, fn (Builder $query) => $query->sharedLock())->get()
            ->map(fn (FeePlanInstalment $row): InstalmentFacts => new InstalmentFacts($row->id, $row->plan, $row->covers_from, $row->covers_to, $row->issue_on, $row->due_on))
            ->all());

        $heads = [];
        foreach (FeeHead::query()->live()->orderBy('position')->orderBy('code')->get() as $head) {
            $heads[$head->id] = $head;
        }

        $admissionHeads = FeeHead::query()->where('basis', FeeBasis::OnceOnAdmission)->select('id');
        $existing = array_values(FeeCharge::query()
            ->where(fn (Builder $query) => $query->where('enrolment_id', $enrolment->id)
                ->orWhere(fn (Builder $query) => $query->where('student_id', $enrolment->student_id)->whereIn('fee_head_id', $admissionHeads)))
            ->get(['fee_head_id', 'covers_from', 'covers_to'])
            ->map(fn (FeeCharge $charge): ExistingCharge => new ExistingCharge($charge->fee_head_id, $charge->covers_from, $charge->covers_to))
            ->all());

        return new self(
            self::facts($enrolment),
            $fees,
            $plans,
            $assigned,
            $heads,
            SchedulePrices::forYear($enrolment->academic_year_id),
            $calendar,
            $existing,
            new FeesStart($start, $settings->int('fees.late_issue_due_days')),
            RoundingMode::from($settings->string('fees.rounding')),
        );
    }

    /** The enrolment as the calculation reads it; its first enrolment when no earlier year of the student's is kept. */
    private static function facts(Enrolment $enrolment): EnrolmentFacts
    {
        $earlier = Enrolment::query()->where('student_id', $enrolment->student_id)->whereKeyNot($enrolment->id)
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('academicYear', fn (Builder $query) => $query->where('starts_on', '<', $enrolment->academicYear->starts_on->toDateString()))
            ->exists();

        return new EnrolmentFacts(
            $enrolment->status,
            CarbonImmutable::parse($enrolment->joined_on->toDateString()),
            $enrolment->left_on === null ? null : CarbonImmutable::parse($enrolment->left_on->toDateString()),
            $enrolment->class_id,
            ! $earlier,
        );
    }
}

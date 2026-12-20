<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\SaveScheduleDraft;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\Calculation\InstalmentAmount;
use App\Modules\Fees\Calculation\PriceBook;
use App\Modules\Fees\Calculation\PriceVersion;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Support\DiscountRate;
use App\Modules\Fees\Support\FeesTemplate;
use App\Modules\Fees\Support\FeeYear;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\Fees\Support\SchedulePrices;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use App\Platform\Settings\Settings;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\Options;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/schedule?year=&version=`: one academic year's fee schedule (design 7.1). The year's draft is a grid of the
 * generated heads by class (every class, then each class overriding it), each a money field holding the monthly
 * price of a plan head or the whole of a once head, and each plan's discount in percent with, beside it, the days
 * within which it must be paid to be earned (pilot plan F2.1; blank: taken when the charge is issued); the plans'
 * instalments and year totals are shown as calculated (InstalmentAmount, with the template's instalments and months
 * per plan). Save draft keeps it (SaveScheduleDraft). Publish asks for the effective month (one of the year's twelve
 * fee months, the first no published version has by default) and confirms; then PublishSchedule writes the grid
 * shown and publishes it in one transaction, so what is published is what was submitted (ruling I1). Published
 * versions are read-only; a year with no draft gets "Start a draft" (StartScheduleDraft, from the latest published
 * prices). fees.setup.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Schedule extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The key of the every-class column in $amounts. */
    public const string EVERY_CLASS = 'all';

    /** The year shown: URL state, checked against the school's own years. */
    #[Url]
    public string $year = '';

    /** The version shown: URL state, one of the year's (its draft by default, else its latest published one). */
    #[Url]
    public string $version = '';

    /** The draft being edited, when the version shown is the year's draft. */
    #[Locked]
    public ?string $draftId = null;

    /** @var array<string, array<string, string>> head id => class id (or EVERY_CLASS) => the amount as typed */
    public array $amounts = [];

    /** @var array<string, string> FeePlan value => the discount as typed, in percent (the Action's plan_rates) */
    public array $planRates = [];

    /** @var array<string, string> FeePlan value => the days to pay within as typed, blank for none (the Action's plan_pay_by) */
    public array $planPayBy = [];

    /** The effective month chosen for publishing (Y-m-d, a first of month). */
    public string $effectiveFrom = '';

    /** Whether the publish confirm dialog is open. Set only by askPublish(); publish() needs it. */
    #[Locked]
    public bool $confirming = false;

    /** @var array{year: AcademicYear|null, versions: list<FeeScheduleVersion>, shown: FeeScheduleVersion|null, heads: list<FeeHead>, classes: array<string, string>}|null this request's reads (state()) */
    private ?array $state = null;

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $this->load();
    }

    public function updatedYear(): void
    {
        $this->version = '';
        $this->load();
    }

    public function startDraft(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $year = $this->state()['year'];

        if ($year !== null) {
            $this->version = app(StartScheduleDraft::class)->handle($year)->id;
            $this->load();
        }
    }

    public function save(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        if ($this->draftId !== null && $this->submit(fn (array $lines, array $rates, array $payBy) => app(SaveScheduleDraft::class)->handle($this->draft(), $lines, $rates, $payBy))) {
            $this->showSaved(__('fees.schedule.saved'));
        }
    }

    public function askPublish(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $this->confirming = $this->draftId !== null;
    }

    public function cancelPublish(): void
    {
        $this->confirming = false;
    }

    public function publish(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        // Only from the confirm dialog (M5).
        if (! $this->confirming || $this->draftId === null) {
            return;
        }
        $this->confirming = false;

        $published = $this->submit(fn (array $lines, array $rates, array $payBy) => app(PublishSchedule::class)->handle(
            $this->draft(),
            FieldInput::isDate($this->effectiveFrom) ? CarbonImmutable::parse($this->effectiveFrom) : throw new FieldError('effective_from', 'fees.schedule.month_outside_year'),
            $lines,
            $rates,
            $payBy,
        ));

        if ($published) {
            $this->finishSave(__('fees.schedule.published', ['month' => CarbonImmutable::parse($this->effectiveFrom)->translatedFormat('F Y')]), 'fees.schedule', ['year' => $this->year, 'version' => $this->draftId]);
        }
    }

    public function render(): View
    {
        ['year' => $year, 'versions' => $versions, 'shown' => $shown, 'heads' => $heads, 'classes' => $classes] = $this->state();
        $months = [];
        foreach ($year === null ? [] : FeeYear::months($year) as $month) {
            $months[$month->toDateString()] = $month->translatedFormat('F Y');
        }

        return view('fees::livewire.schedule', [
            'yearModel' => $year,
            'yearOptions' => AcademicYear::pickerOptions(),
            'shown' => $shown,
            'versions' => array_map(fn (FeeScheduleVersion $version): array => [
                'id' => $version->id,
                'label' => $version->isDraft()
                    ? __('fees.schedule.version_draft')
                    : __('fees.schedule.version_published', ['month' => $version->effective_from->translatedFormat('F Y')]),
                'current' => $version->id === $shown?->id,
            ], $versions),
            'hasDraft' => array_filter($versions, fn (FeeScheduleVersion $version): bool => $version->isDraft()) !== [],
            'heads' => $heads,
            'classes' => $classes,
            'publishedLines' => $shown !== null && ! $shown->isDraft() ? self::linesOf($shown, $heads, $classes) : [],
            'publishedRates' => $shown !== null && ! $shown->isDraft() ? self::ratesOf($shown) : [],
            'publishedPayBy' => $shown !== null && ! $shown->isDraft() ? $shown->payBy() : [],
            // The plans of the version shown whose discount is above nothing: with a fixed last day, each is earned by it.
            'discounted' => $shown === null ? [] : array_keys(array_filter($shown->rates(), fn (string $rate): bool => ! DiscountRate::isNone($rate))),
            // The school's fixed last day, "31 March", when it has one: it stands in place of each plan's days.
            'lastDay' => ($stored = PlanDiscountLastDay::stored()) === null ? null : PlanDiscountLastDay::label($stored),
            'planLabels' => Options::fromEnum(FeePlan::class, 'fees.plan.'),
            'totals' => $shown === null ? [] : $this->totals($shown, $versions, $year, $heads, $classes),
            'effectiveLabel' => $shown === null ? '' : ($shown->isDraft()
                ? (FieldInput::isDate($this->effectiveFrom) ? CarbonImmutable::parse($this->effectiveFrom)->translatedFormat('F Y') : '')
                : $shown->effective_from->translatedFormat('F Y')),
            'months' => $months,
        ])->title(__('fees.schedule.title'));
    }

    /**
     * Runs $action with the grid as the Actions take it, each line keyed by its cell, so a refusal shows under its
     * cell (or field); true when it went through.
     *
     * @param  \Closure(array<string, array{head_id: string, class_id: string|null, amount: Money}>, array<string, string>, array<string, string|null>): mixed  $action
     */
    private function submit(\Closure $action): bool
    {
        return $this->attempt(function () use ($action): void {
            $lines = [];
            foreach ($this->amounts as $headId => $row) {
                foreach (array_keys($row) as $classKey) {
                    $cell = "amounts.{$headId}.{$classKey}";
                    $amount = $this->moneyOrNull($cell);
                    if ($amount !== null) {
                        $lines[$cell] = ['head_id' => (string) $headId, 'class_id' => $classKey === self::EVERY_CLASS ? null : (string) $classKey, 'amount' => $amount];
                    }
                }
            }

            $rates = [];
            foreach (FeePlan::cases() as $plan) {
                $rates[$plan->value] = DiscountRate::fromPercent($this->planRates[$plan->value] ?? '') ?? throw new FieldError("plan_rates.{$plan->value}", 'fees.schedule.rate_invalid');
            }

            // Blank is none; anything else goes to the Action as typed, which checks it.
            $payBy = [];
            foreach (FeePlan::cases() as $plan) {
                $typed = trim($this->planPayBy[$plan->value] ?? '');
                $payBy[$plan->value] = $typed === '' ? null : $typed;
            }

            $action($lines, $rates, $payBy);
        }, fields: function (): array {
            // A cell keeps its name (a head's id is no camelCase); `plan_rates.x` is `planRates.x` as it is.
            $cells = [];
            foreach ($this->amounts as $headId => $row) {
                foreach (array_keys($row) as $classKey) {
                    $cells["amounts.{$headId}.{$classKey}"] = "amounts.{$headId}.{$classKey}";
                }
            }

            return $cells;
        });
    }

    /** Fills the grid and the discounts from the version shown, and the publish month's default. */
    private function load(): void
    {
        $this->state = null;
        ['year' => $year, 'versions' => $versions, 'shown' => $shown, 'heads' => $heads, 'classes' => $classes] = $this->state();
        $this->year = $year->id ?? '';
        $this->version = $shown->id ?? '';
        $this->draftId = $shown !== null && $shown->isDraft() ? $shown->id : null;
        $this->confirming = false;
        $this->resetErrorBag();
        $this->amounts = $this->planRates = $this->planPayBy = [];

        if ($year === null || $shown === null) {
            return;
        }

        foreach ($heads as $head) {
            foreach ([self::EVERY_CLASS, ...array_keys($classes)] as $classKey) {
                $this->amounts[$head->id][$classKey] = '';
            }
        }
        foreach ($shown->priceLines() as $line) {
            $this->amounts[$line['head_id']][$line['class_id'] ?? self::EVERY_CLASS] = $line['amount']->formatPlain();
        }
        $rates = $shown->rates();
        $payBy = $shown->payBy();
        foreach (FeePlan::cases() as $plan) {
            $this->planRates[$plan->value] = DiscountRate::toPercent($rates[$plan->value] ?? '0');
            $this->planPayBy[$plan->value] = (string) ($payBy[$plan->value] ?? '');
        }

        $this->effectiveFrom = self::defaultMonth($year, $versions)->toDateString();
    }

    /**
     * The first fee month no published version has, else the year's first (the Action refuses a taken one).
     *
     * @param  list<FeeScheduleVersion>  $versions
     */
    private static function defaultMonth(AcademicYear $year, array $versions): CarbonImmutable
    {
        $taken = [];
        foreach ($versions as $version) {
            if (! $version->isDraft()) {
                $taken[] = $version->effective_from->toDateString();
            }
        }

        foreach (FeeYear::months($year) as $month) {
            if (! in_array($month->toDateString(), $taken, true)) {
                return $month;
            }
        }

        return FeeYear::firstMonth($year);
    }

    /**
     * This request's reads, once: the year (`year`, else current, else latest), its versions (the draft first, then
     * latest effective month first), the version shown (the URL's if it is one of them, else the draft, else the
     * latest published), and the grid's heads and classes.
     *
     * @return array{year: AcademicYear|null, versions: list<FeeScheduleVersion>, shown: FeeScheduleVersion|null, heads: list<FeeHead>, classes: array<string, string>}
     */
    private function state(): array
    {
        if ($this->state !== null) {
            return $this->state;
        }

        $year = AcademicYear::resolve($this->year === '' ? null : $this->year);
        $versions = $year === null ? [] : array_values(FeeScheduleVersion::query()->where('academic_year_id', $year->id)
            ->with(['lines', 'terms'])->orderByDesc('effective_from')->get()
            ->sortBy(fn (FeeScheduleVersion $version): int => $version->isDraft() ? 0 : 1)->values()->all());

        $shown = null;
        foreach ($versions as $version) {
            if (Str::isUuid($this->version) && $version->id === $this->version) {
                $shown = $version;
            }
        }
        $shown ??= $versions[0] ?? null;

        return $this->state = ['year' => $year, 'versions' => $versions, 'shown' => $shown, 'heads' => self::heads($shown), 'classes' => self::classes($shown)];
    }

    private function draft(): FeeScheduleVersion
    {
        return FeeScheduleVersion::query()->whereKey($this->draftId)->firstOrFail();
    }

    /**
     * The heads the grid shows: the live generated heads, in list order, and any head the version prices.
     *
     * @return list<FeeHead>
     */
    private static function heads(?FeeScheduleVersion $version): array
    {
        $priced = $version?->lines->pluck('fee_head_id')->all() ?? [];

        return array_values(FeeHead::query()
            ->where(fn ($query) => $query->where(fn ($live) => $live->whereNull('archived_at')->where('basis', '<>', FeeBasis::AdHoc))->orWhereIn('id', $priced))
            ->orderBy('position')->get()->all());
    }

    /**
     * The class columns after every class: the active classes, in the school's order, and any class the version prices.
     *
     * @return array<string, string> class id => name
     */
    private static function classes(?FeeScheduleVersion $version): array
    {
        $priced = array_filter($version?->lines->pluck('class_id')->all() ?? []);

        $classes = [];
        foreach (SchoolClass::query()->where(fn ($query) => $query->whereNull('archived_at')->orWhereIn('id', $priced))->inOrder()->get() as $class) {
            $classes[$class->id] = $class->name;
        }

        return $classes;
    }

    /**
     * The published version's lines, for its read-only view, as stored (never the screen's typed state), in the
     * grid's order (heads, then every class and each class): [head, class, amount].
     *
     * @param  list<FeeHead>  $heads
     * @param  array<string, string>  $classes
     * @return list<array{string, string, string}>
     */
    private static function linesOf(FeeScheduleVersion $version, array $heads, array $classes): array
    {
        $stored = [];
        foreach ($version->priceLines() as $line) {
            $stored[$line['head_id']][$line['class_id'] ?? self::EVERY_CLASS] = $line['amount'];
        }

        $lines = [];
        foreach ($heads as $head) {
            foreach ([self::EVERY_CLASS => __('fees.schedule.every_class'), ...$classes] as $classKey => $className) {
                if (isset($stored[$head->id][$classKey])) {
                    $lines[] = [$head->name, $className, $stored[$head->id][$classKey]->format()];
                }
            }
        }

        return $lines;
    }

    /**
     * The published version's plan discounts in percent, as stored, by FeePlan value.
     *
     * @return array<string, string>
     */
    private static function ratesOf(FeeScheduleVersion $version): array
    {
        $rates = $version->rates();
        $percent = [];
        foreach (FeePlan::cases() as $plan) {
            $percent[$plan->value] = DiscountRate::toPercent($rates[$plan->value] ?? '0');
        }

        return $percent;
    }

    /**
     * Each plan head's priced cells with each plan's instalment and year total, as calculated: from what is typed for
     * a draft (a cell or discount that does not read yet is left out), from what is stored for a published version.
     *
     * @param  list<FeeHead>  $heads
     * @param  array<string, string>  $classes
     *                                          With a version before the one shown (its month: the draft's chosen one), each instalment that month falls inside
     *                                          is shown as it is charged (phase C review I2, ruled: split): its months before the month at the earlier
     *                                          version's price and rate, the rest at the shown one's (InstalmentAmount::over, as ExpectedCharges splits it).
     * @param  list<FeeScheduleVersion>  $versions  the year's
     *                                              Under pay-by days (pilot plan F2.1) an instalment is shown at the full price it is issued at, with what paying in
     *                                              time takes off the year ("less").
     * @return list<array{label: string, plans: array<string, array{count: int, each: string, year: string, less: string|null, split: list<array{month: string, amount: string}>}>}>
     */
    private function totals(FeeScheduleVersion $shown, array $versions, ?AcademicYear $year, array $heads, array $classes): array
    {
        $amounts = $this->amounts;
        $planRates = $this->planRates;
        $payBy = array_map(self::readDays(...), $this->planPayBy);
        if (! $shown->isDraft()) {
            $payBy = $shown->payBy();
            $amounts = [];
            foreach ($shown->priceLines() as $line) {
                $amounts[$line['head_id']][$line['class_id'] ?? self::EVERY_CLASS] = $line['amount']->formatPlain();
            }
            $planRates = self::ratesOf($shown);
        }

        $plans = FeesTemplate::rows()['calendar']['plans'];
        $rounding = RoundingMode::from(app(Settings::class)->string('fees.rounding'));
        $rates = [];
        foreach (FeePlan::cases() as $plan) {
            $rates[$plan->value] = DiscountRate::fromPercent($planRates[$plan->value] ?? '');
        }

        $effective = $shown->isDraft()
            ? (FieldInput::isDate($this->effectiveFrom) ? CarbonImmutable::parse($this->effectiveFrom)->startOfMonth() : null)
            : CarbonImmutable::parse($shown->effective_from->toDateString());
        // [the prices from the month, the month, the year's fee months], when a version comes before it.
        $book = $effective === null || $year === null ? null : self::bookUpTo($effective, $shown, $versions, $amounts, $rates, $payBy);
        $splitting = $book === null ? null : [$book, $effective, FeeYear::months($year)];
        // With a fixed last day every plan discount is one to earn, days or none (review I3).
        $fixedDay = PlanDiscountLastDay::stored() !== null;

        $totals = [];
        foreach ($heads as $head) {
            if ($head->basis !== FeeBasis::Plan) {
                continue;
            }
            foreach ([self::EVERY_CLASS => __('fees.schedule.every_class'), ...$classes] as $classKey => $className) {
                $monthly = self::readAmount($amounts[$head->id][$classKey] ?? '');
                if ($monthly === null) {
                    continue;
                }
                $row = ['label' => "{$head->name} · {$className}", 'plans' => []];
                foreach (FeePlan::cases() as $plan) {
                    [$count, $months] = $plans[$plan->value];
                    $rate = $rates[$plan->value];
                    if ($rate !== null) {
                        $earned = ($fixedDay || ($payBy[$plan->value] ?? null) !== null) && ! DiscountRate::isNone($rate);
                        $each = InstalmentAmount::of($monthly, $months, $earned ? '0' : $rate, $rounding);
                        $less = $earned ? InstalmentAmount::discount($monthly, $months, $rate, $rounding)->times($count)->format() : null;
                        $split = $splitting === null ? [] : self::split(...$splitting, months: $months, headId: $head->id, classKey: $classKey, plan: $plan, rounding: $rounding, fixedDay: $fixedDay);
                        $row['plans'][$plan->value] = ['count' => $count, 'each' => $each->format(), 'year' => $each->times($count)->format(), 'less' => $less, 'split' => $split];
                    }
                }
                $totals[] = $row;
            }
        }

        return $totals;
    }

    /**
     * The prices as they stand from $effective: the year's published versions before it (not the one shown), then the
     * one shown, as typed for a draft ($amounts, $rates), from $effective. Null when none comes before it (nothing to
     * split from).
     *
     * @param  list<FeeScheduleVersion>  $versions
     * @param  array<string, array<string, string>>  $amounts
     * @param  array<string, string|null>  $rates
     * @param  array<string, int|null>  $payBy
     */
    private static function bookUpTo(CarbonImmutable $effective, FeeScheduleVersion $shown, array $versions, array $amounts, array $rates, array $payBy): ?PriceBook
    {
        $earlier = [];
        foreach ($versions as $version) {
            if ($version->id !== $shown->id && ! $version->isDraft() && $version->effective_from->toDateString() < $effective->toDateString()) {
                $earlier[] = SchedulePrices::version($version);
            }
        }
        if ($earlier === []) {
            return null;
        }

        $lines = [];
        foreach ($amounts as $headId => $byClass) {
            foreach ($byClass as $classKey => $typed) {
                $amount = self::readAmount($typed);
                if ($amount !== null) {
                    $lines[] = ['id' => "{$headId}:{$classKey}", 'head_id' => (string) $headId, 'class_id' => $classKey === self::EVERY_CLASS ? null : (string) $classKey, 'amount' => $amount];
                }
            }
        }

        return new PriceBook([...$earlier, new PriceVersion($effective, $lines, array_map(fn (?string $rate): string => $rate ?? '0', $rates), $payBy)]);
    }

    /**
     * Each instalment of $plan ($months long, over the year's fee months) that $effective falls inside, after its first
     * month: the month it starts and what it is charged, split at $effective.
     *
     * @param  list<CarbonImmutable>  $yearMonths
     * @return list<array{month: string, amount: string}>
     */
    private static function split(PriceBook $book, CarbonImmutable $effective, array $yearMonths, int $months, string $headId, string $classKey, FeePlan $plan, RoundingMode $rounding, bool $fixedDay): array
    {
        // The every-class row is priced by the every-class line: no class has the empty id.
        $classId = $classKey === self::EVERY_CLASS ? '' : $classKey;

        if ($months < 1) {
            return [];
        }
        $split = [];
        foreach (array_chunk($yearMonths, $months) as $instalment) {
            $last = $instalment[count($instalment) - 1];
            if ($instalment[0]->lessThan($effective) && ! $last->lessThan($effective)) {
                $priced = [];
                foreach ($instalment as $month) {
                    $line = $book->unitPrice($headId, $classId, $month);
                    if ($line !== null) {
                        // A discount to earn (days on the term, or the school's fixed last day) is charged in full (pilot
                        // plan F2.1), so the split shows the full price.
                        $priced[] = [$month, $line->amount, ! $fixedDay && $book->payByDays($plan, $month) === null ? $book->discountRate($plan, $month) : '0'];
                    }
                }
                $split[] = ['month' => $instalment[0]->translatedFormat('F Y'), 'amount' => InstalmentAmount::over($priced, $rounding)->format()];
            }
        }

        return $split;
    }

    /** Typed days that read as a whole number from 0 to 366, or null (blank, or not yet days). */
    private static function readDays(string $typed): ?int
    {
        $typed = trim($typed);

        return preg_match('/^\d{1,3}$/', $typed) === 1 && (int) $typed <= SaveScheduleDraft::MAX_PAY_BY_DAYS ? (int) $typed : null;
    }

    /** A typed amount above zero, or null when blank or not yet an amount. */
    private static function readAmount(string $typed): ?Money
    {
        try {
            $amount = Money::parse(trim($typed));
        } catch (InvalidAmount) {
            return null;
        }

        return $amount->isPositive() ? $amount : null;
    }
}

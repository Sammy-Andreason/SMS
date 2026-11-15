<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\SaveScheduleDraft;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\Calculation\InstalmentAmount;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\FeesTemplate;
use App\Modules\Fees\Support\FeeYear;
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
 * price of a plan head or the whole of a once head, and the three plans' discounts in percent; the plans'
 * instalments and year totals are shown as calculated (InstalmentAmount, with the template's instalments and months
 * per plan). Save draft keeps it (SaveScheduleDraft); Publish asks for the effective month, one of the year's twelve
 * fee months, and confirms, then saves and publishes (PublishSchedule), so what is published is what is shown.
 * Published versions are read-only; a year with none or with only published ones gets "Start a draft"
 * (StartScheduleDraft, from the latest published prices). fees.setup.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Schedule extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    public const string PERMISSION = 'fees.setup.manage';

    /** The key of the every-class column in $amounts. */
    public const string EVERY_CLASS = 'all';

    /** A discount as typed, in percent: up to 99.9999. */
    private const string PERCENT = '/^\d{1,2}(?:\.\d{1,4})?$/D';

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

    /** @var array<string, string> FeePlan value => the discount as typed, in percent */
    public array $rates = [];

    /** The effective month chosen for publishing (Y-m-d, a first of month). */
    public string $effectiveFrom = '';

    /** Whether the publish confirm dialog is open. Set only by askPublish(). */
    public bool $confirming = false;

    public function mount(): void
    {
        $this->requirePermission(self::PERMISSION);
        $this->load();
    }

    public function updatedYear(): void
    {
        $this->version = '';
        $this->load();
    }

    public function startDraft(): void
    {
        $this->requirePermission(self::PERMISSION);
        $year = $this->resolvedYear();

        if ($year !== null) {
            $draft = app(StartScheduleDraft::class)->handle($year);
            $this->version = $draft->id;
            $this->load();
        }
    }

    public function save(): void
    {
        $this->requirePermission(self::PERMISSION);

        if ($this->saveDraft()) {
            $this->showSaved(__('fees.schedule.saved'));
        }
    }

    public function askPublish(): void
    {
        $this->requirePermission(self::PERMISSION);
        $this->resetErrorBag();
        $year = $this->resolvedYear();

        if ($year === null || ! FieldInput::isDate($this->effectiveFrom) || ! FeeYear::isFeeMonth($year, CarbonImmutable::parse($this->effectiveFrom))) {
            $this->addError('effectiveFrom', __('fees.schedule.month_outside_year'));

            return;
        }

        $this->confirming = $this->draftId !== null;
    }

    public function cancelPublish(): void
    {
        $this->confirming = false;
    }

    public function publish(): void
    {
        $this->requirePermission(self::PERMISSION);
        $this->confirming = false;

        if (! $this->saveDraft()) {
            return;
        }

        $published = $this->attempt(fn () => app(PublishSchedule::class)->handle(
            $this->draft(),
            FieldInput::isDate($this->effectiveFrom) ? CarbonImmutable::parse($this->effectiveFrom) : throw new FieldError('effective_from', 'fees.schedule.month_outside_year'),
        ));

        if ($published) {
            $this->finishSave(__('fees.schedule.published', ['month' => CarbonImmutable::parse($this->effectiveFrom)->translatedFormat('F Y')]), 'fees.schedule', ['year' => $this->year, 'version' => $this->draftId]);
        }
    }

    public function render(): View
    {
        $year = $this->resolvedYear();
        $version = $this->shownVersion();
        $heads = $this->heads($version);
        $classes = $this->classes($version);

        return view('fees::livewire.schedule', [
            'yearModel' => $year,
            'yearOptions' => AcademicYear::pickerOptions(),
            'shown' => $version,
            'versions' => $year === null ? [] : $this->versions($year),
            'hasDraft' => $year !== null && FeeScheduleVersion::query()->where('academic_year_id', $year->id)->where('status', ScheduleStatus::Draft)->exists(),
            'heads' => $heads,
            'classes' => $classes,
            'publishedLines' => $version !== null && ! $version->isDraft() ? $this->linesOf($version) : [],
            'planLabels' => Options::fromEnum(FeePlan::class, 'fees.plan.'),
            'totals' => $this->totals($version, $heads, $classes),
            'months' => $year === null ? [] : array_combine(
                array_map(fn (CarbonImmutable $month): string => $month->toDateString(), FeeYear::months($year)),
                array_map(fn (CarbonImmutable $month): string => $month->translatedFormat('F Y'), FeeYear::months($year)),
            ),
        ])->title(__('fees.schedule.title'));
    }

    /** Saves the grid into the draft; false when it was refused (the message is under its field). */
    private function saveDraft(): bool
    {
        if ($this->draftId === null) {
            return false;
        }

        return $this->attempt(function (): void {
            $lines = [];
            foreach ($this->amounts as $headId => $row) {
                foreach ($row as $classKey => $typed) {
                    $property = "amounts.{$headId}.{$classKey}";
                    $amount = $this->moneyOrNull($property);
                    if ($amount !== null) {
                        $lines[] = ['head_id' => (string) $headId, 'class_id' => $classKey === self::EVERY_CLASS ? null : (string) $classKey, 'amount' => $amount];
                    }
                }
            }

            app(SaveScheduleDraft::class)->handle($this->draft(), $lines, $this->typedRates());
        }, fields: function (): array {
            // The grid's fields keep their names (a head's id is no camelCase), a line's refusal goes to its cell
            // (the lines are the cells not left blank, in order), and a plan's rate to its field.
            $fields = [];
            $index = 0;
            foreach ($this->amounts as $headId => $row) {
                foreach ($row as $classKey => $typed) {
                    $property = "amounts.{$headId}.{$classKey}";
                    $fields[$property] = $property;
                    if (trim($typed) !== '') {
                        $fields['lines.'.$index++] = $property;
                    }
                }
            }
            foreach (FeePlan::cases() as $plan) {
                $fields["plan_rates.{$plan->value}"] = "rates.{$plan->value}";
            }

            return $fields;
        });
    }

    /**
     * The discounts typed, as rates (`5` percent is `0.05`); blank is none.
     *
     * @return array<string, string>
     */
    private function typedRates(): array
    {
        $rates = [];
        foreach (FeePlan::cases() as $plan) {
            $rates[$plan->value] = self::rateOf($this->rates[$plan->value] ?? '') ?? throw new FieldError("rates.{$plan->value}", 'fees.schedule.rate_invalid');
        }

        return $rates;
    }

    /** A percent as typed, as a rate of six places; blank is 0; null when it is not a percent below 100. */
    private static function rateOf(string $typed): ?string
    {
        $typed = trim($typed);

        if ($typed === '') {
            return '0';
        }

        return preg_match(self::PERCENT, $typed) === 1 && is_numeric($typed) ? bcdiv($typed, '100', 6) : null;
    }

    /** A rate as the percent the field shows: `0.050000` is `5`, `0.125000` is `12.5`. */
    private static function percentOf(string $rate): string
    {
        $percent = is_numeric($rate) ? bcmul($rate, '100', 4) : '0';

        return str_contains($percent, '.') ? rtrim(rtrim($percent, '0'), '.') : $percent;
    }

    /** Fills the grid and the discounts from the version shown, and the publish month's default. */
    private function load(): void
    {
        $year = $this->resolvedYear();
        $this->year = $year->id ?? '';
        $version = $this->shownVersion();
        $this->version = $version->id ?? '';
        $this->draftId = $version !== null && $version->isDraft() ? $version->id : null;
        $this->confirming = false;
        $this->resetErrorBag();

        $this->amounts = [];
        $this->rates = [];
        if ($version === null) {
            return;
        }

        foreach ($this->heads($version) as $head) {
            foreach ([self::EVERY_CLASS, ...array_keys($this->classes($version))] as $classKey) {
                $this->amounts[$head->id][$classKey] = '';
            }
        }
        foreach ($version->lines as $line) {
            $this->amounts[$line->fee_head_id][$line->class_id ?? self::EVERY_CLASS] = $line->amount->formatPlain();
        }
        foreach (FeePlan::cases() as $plan) {
            $this->rates[$plan->value] = '0';
        }
        foreach ($version->terms as $term) {
            $this->rates[$term->plan->value] = self::percentOf($term->discount_rate);
        }

        if ($year !== null) {
            $this->effectiveFrom = $this->defaultMonth($year)->toDateString();
        }
    }

    /** The first fee month no published version has, else the year's first (the screen refuses a taken one). */
    private function defaultMonth(AcademicYear $year): CarbonImmutable
    {
        $taken = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->where('status', ScheduleStatus::Published)
            ->pluck('effective_from')->map(fn (mixed $date): string => CarbonImmutable::parse(is_string($date) ? $date : '')->toDateString())->all();

        foreach (FeeYear::months($year) as $month) {
            if (! in_array($month->toDateString(), $taken, true)) {
                return $month;
            }
        }

        return FeeYear::firstMonth($year);
    }

    private function resolvedYear(): ?AcademicYear
    {
        return AcademicYear::resolve($this->year === '' ? null : $this->year);
    }

    /** The version named in the URL if it is one of the year's, else the year's draft, else its latest published. */
    private function shownVersion(): ?FeeScheduleVersion
    {
        $year = $this->resolvedYear();
        if ($year === null) {
            return null;
        }

        $versions = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with(['lines', 'terms']);

        return (Str::isUuid($this->version) ? (clone $versions)->whereKey($this->version)->first() : null)
            ?? (clone $versions)->where('status', ScheduleStatus::Draft)->first()
            ?? (clone $versions)->orderByDesc('effective_from')->first();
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
    private function heads(?FeeScheduleVersion $version): array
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
    private function classes(?FeeScheduleVersion $version): array
    {
        $priced = array_filter($version?->lines->pluck('class_id')->all() ?? []);

        $classes = [];
        foreach (SchoolClass::query()->where(fn ($query) => $query->whereNull('archived_at')->orWhereIn('id', $priced))->inOrder()->get() as $class) {
            $classes[$class->id] = $class->name;
        }

        return $classes;
    }

    /**
     * The published version's lines, for its read-only view: [head, class, amount], in the heads' order, every class
     * first and then the classes' order.
     *
     * @return list<array{string, string, string}>
     */
    private function linesOf(FeeScheduleVersion $version): array
    {
        $heads = $classes = [];
        foreach (FeeHead::query()->get() as $head) {
            $heads[$head->id] = $head->name;
        }
        $classOrder = [];
        foreach (SchoolClass::query()->get() as $class) {
            $classes[$class->id] = $class->name;
            $classOrder[$class->id] = $class->position;
        }

        $positions = FeeHead::query()->pluck('position', 'id')->all();
        $lines = $version->lines->sortBy([
            fn (FeeScheduleLine $x, FeeScheduleLine $y): int => ($positions[$x->fee_head_id] ?? 0) <=> ($positions[$y->fee_head_id] ?? 0),
            fn (FeeScheduleLine $x, FeeScheduleLine $y): int => [$x->class_id !== null, $classOrder[$x->class_id ?? ''] ?? 0] <=> [$y->class_id !== null, $classOrder[$y->class_id ?? ''] ?? 0],
        ]);

        return array_values($lines->map(fn (FeeScheduleLine $line): array => [
            $heads[$line->fee_head_id] ?? '',
            $line->class_id === null ? __('fees.schedule.every_class') : ($classes[$line->class_id] ?? ''),
            $line->amount->format(),
        ])->all());
    }

    /**
     * Each plan head's priced cells with each plan's instalment and year total, as calculated from what is shown
     * (a cell or discount that does not read yet is left out).
     *
     * @param  list<FeeHead>  $heads
     * @param  array<string, string>  $classes
     * @return list<array{label: string, plans: array<string, array{count: int, each: string, year: string}>}>
     */
    private function totals(?FeeScheduleVersion $version, array $heads, array $classes): array
    {
        if ($version === null) {
            return [];
        }

        $plans = FeesTemplate::rows()['calendar']['plans'];
        $rounding = RoundingMode::from(app(Settings::class)->string('fees.rounding'));
        $rates = [];
        foreach (FeePlan::cases() as $plan) {
            $rates[$plan->value] = self::rateOf($this->rates[$plan->value] ?? '');
        }

        $totals = [];
        foreach ($heads as $head) {
            if ($head->basis !== FeeBasis::Plan) {
                continue;
            }
            foreach ([self::EVERY_CLASS => __('fees.schedule.every_class'), ...$classes] as $classKey => $className) {
                $monthly = self::readAmount($this->amounts[$head->id][$classKey] ?? '');
                if ($monthly === null) {
                    continue;
                }
                $row = ['label' => "{$head->name} · {$className}", 'plans' => []];
                foreach (FeePlan::cases() as $plan) {
                    [$count, $months] = $plans[$plan->value];
                    $rate = $rates[$plan->value];
                    if ($rate !== null) {
                        $each = InstalmentAmount::of($monthly, $months, $rate, $rounding);
                        $row['plans'][$plan->value] = ['count' => $count, 'each' => $each->format(), 'year' => $each->times($count)->format()];
                    }
                }
                $totals[] = $row;
            }
        }

        return $totals;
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

    /**
     * The year's versions, latest effective month first, the draft on top.
     *
     * @return list<array{id: string, label: string, current: bool}>
     */
    private function versions(AcademicYear $year): array
    {
        $versions = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->orderByDesc('effective_from')->get()
            ->sortBy(fn (FeeScheduleVersion $version): int => $version->isDraft() ? 0 : 1)->values();

        return array_values($versions->map(fn (FeeScheduleVersion $version): array => [
            'id' => $version->id,
            'label' => $version->isDraft()
                ? __('fees.schedule.version_draft')
                : __('fees.schedule.version_published', ['month' => $version->effective_from->translatedFormat('F Y')]),
            'current' => $version->id === $this->version,
        ])->all());
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\AssignFeeHead;
use App\Modules\Fees\Actions\EndFeeHead;
use App\Modules\Fees\Actions\EnsureFeeEnrolment;
use App\Modules\Fees\Actions\SetBillingPeriod;
use App\Modules\Fees\Actions\SetPlanForMany;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Queries\FeeMonths;
use App\Modules\Fees\Queries\FeeSetupRows;
use App\Modules\Fees\Support\FeeEnrolmentView;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\Options;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/setup?section=`: Fee setup by class (design 7.1). A section's students (Queries\FeeSetupRows) with their
 * plan, billing period, own heads and (C6) concessions, those still on the defaults marked and, with the filter,
 * shown alone. "Set plan for selected" puts the chosen students on a plan from a fee month (SetPlanForMany); a
 * student's row opens their billing period (SetBillingPeriod) and own heads (AssignFeeHead, EndFeeHead).
 *
 * Showing the screen makes nothing: a student with no fee enrolment is shown on the defaults, and their fee
 * enrolment is made (EnsureFeeEnrolment) only when the office first changes their fees. Every student id the
 * browser sends is checked against the section's students again. fees.enrolment.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class FeeSetup extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The year shown: URL state, checked against the school's own years. */
    #[Url]
    public string $year = '';

    /** The section shown: URL state, checked against the year's sections. */
    #[Url]
    public string $section = '';

    /** Only the students still on the defaults. */
    #[Url]
    public bool $defaultsOnly = false;

    /**
     * The students chosen for "set plan for selected", by enrolment (checked against the section on use).
     *
     * @var list<string>
     */
    public array $selected = [];

    public string $plan = 'monthly';

    /** The fee month the plan applies from (`Y-m-d`). */
    public string $fromMonth = '';

    /** The enrolment whose own fee setup is open. Set only by edit(). */
    #[Locked]
    public ?string $editingId = null;

    public string $periodKind = '';

    public string $periodFrom = '';

    public string $periodTo = '';

    /** The head chosen to add: a choice the browser sends, looked up in the school's heads and checked by AssignFeeHead. */
    public string $chosenHead = '';

    public string $headFrom = '';

    public string $headTo = '';

    /** The last month billed for "end" on one of the student's heads. */
    public string $endMonth = '';

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::ENROLMENT);
        $this->load();
    }

    public function updatedYear(): void
    {
        $this->section = '';
        $this->load();
    }

    public function updatedSection(): void
    {
        $this->load();
    }

    /** Puts the chosen students on the plan from the month, in one step. */
    public function setPlan(): void
    {
        $this->requirePermission(FeesPermission::ENROLMENT);
        $section = $this->sectionModel();
        if ($section === null) {
            return;
        }

        if ($this->attempt(function () use ($section): void {
            $enrolments = $this->chosen($section);
            $plan = FeePlan::tryFrom($this->plan) ?? throw new FieldError('plan', 'fees.setup.plan_required');
            $from = $this->feeMonth($this->fromMonth, 'from_month', $section);

            $ids = array_map(fn (Enrolment $enrolment): string => app(EnsureFeeEnrolment::class)->handle($enrolment)->id, $enrolments);
            app(SetPlanForMany::class)->handle($ids, $plan, $from);
        }, fields: ['from_month' => 'fromMonth'])) {
            $this->selected = [];
            $this->showSaved(__('fees.setup.plan_set'));
        }
    }

    /** Opens one student's billing period and heads. */
    public function edit(string $enrolmentId): void
    {
        $this->requirePermission(FeesPermission::ENROLMENT);
        $row = $this->rowOf($enrolmentId);
        $this->resetErrorBag();
        $this->editingId = $row['enrolment']->id;
        $fees = $row['fees'];
        $this->periodKind = ($fees->kind ?? PeriodKind::FullYear)->value;
        $this->periodFrom = $fees->billingFrom?->toDateString() ?? '';
        $this->periodTo = $fees->billingTo?->startOfMonth()->toDateString() ?? '';
        $this->chosenHead = '';
        $this->headFrom = $this->periodFrom;
        $this->headTo = '';
        $this->endMonth = '';
    }

    public function cancelEdit(): void
    {
        $this->editingId = null;
        $this->resetErrorBag();
    }

    public function savePeriod(): void
    {
        $this->requirePermission(FeesPermission::ENROLMENT);
        $row = $this->editingRow();

        if ($this->attempt(fn () => app(SetBillingPeriod::class)->handle(
            app(EnsureFeeEnrolment::class)->handle($row['enrolment']),
            PeriodKind::tryFrom($this->periodKind) ?? throw new FieldError('period_kind', 'fees.setup.kind_required'),
            self::month($this->periodFrom, 'from'),
            self::month($this->periodTo, 'to'),
        ), fields: ['from' => 'periodFrom', 'to' => 'periodTo', 'period_kind' => 'periodKind'])) {
            $this->showSaved(__('fees.setup.period_saved'));
        }
    }

    public function assignHead(): void
    {
        $this->requirePermission(FeesPermission::ENROLMENT);
        $row = $this->editingRow();

        if ($this->attempt(fn () => app(AssignFeeHead::class)->handle(
            app(EnsureFeeEnrolment::class)->handle($row['enrolment']),
            (Str::isUuid($this->chosenHead) ? FeeHead::query()->whereKey($this->chosenHead)->first() : null) ?? throw new FieldError('fee_head_id', 'fees.setup.head_required'),
            self::month($this->headFrom, 'from_month'),
            $this->headTo === '' ? null : self::month($this->headTo, 'to_month'),
        ), fields: ['fee_head_id' => 'chosenHead', 'from_month' => 'headFrom', 'to_month' => 'headTo'])) {
            $this->chosenHead = '';
            $this->headTo = '';
            $this->showSaved(__('fees.setup.head_assigned'));
        }
    }

    /** Ends one of the open student's heads at the end month (included). */
    public function endHead(string $assignmentId): void
    {
        $this->requirePermission(FeesPermission::ENROLMENT);
        $row = $this->editingRow();
        abort_unless($row['fees']->feeEnrolmentId !== null && Str::isUuid($assignmentId), 404);
        $assignment = FeeEnrolmentHead::query()->where('fee_enrolment_id', $row['fees']->feeEnrolmentId)->whereKey($assignmentId)->firstOrFail();

        if ($this->attempt(fn () => app(EndFeeHead::class)->handle($assignment, self::month($this->endMonth, 'to_month')), fields: ['to_month' => 'endMonth'])) {
            $this->endMonth = '';
            $this->showSaved(__('fees.setup.head_ended'));
        }
    }

    public function render(): View
    {
        $year = $this->yearModel();
        $section = $this->sectionModel();
        $rows = $section === null ? [] : FeeSetupRows::forSection($section);
        $month = app(SchoolClock::class)->today()->startOfMonth();
        $school = app(CurrentSchool::class)->require();
        $months = $year === null ? [] : self::monthOptions(self::offeredMonths($year));

        $shown = [];
        $editing = null;
        foreach ($rows as $row) {
            $view = self::rowView($row['enrolment'], $row['fees'], $month, $school);
            if ($row['enrolment']->id === $this->editingId) {
                $editing = $view + ['allHeads' => self::headLabels($row['fees']->heads)];
            }
            if (! $this->defaultsOnly || $row['fees']->onDefaults) {
                $shown[] = $view;
            }
        }

        return view('fees::livewire.fee-setup', [
            'yearModel' => $year,
            'yearOptions' => AcademicYear::pickerOptions(),
            'sectionOptions' => $year === null ? [] : self::sectionOptions($year),
            'sectionModel' => $section,
            'rows' => $shown,
            'editing' => $editing,
            'months' => $months,
            'hasCalendar' => $year !== null && FeeMonths::forYear($year) !== [],
            'planOptions' => Options::fromEnum(FeePlan::class, 'fees.plan.'),
            'kindOptions' => Options::fromEnum(PeriodKind::class, 'fees.period_kind.'),
            'headOptions' => FeeHead::query()->live()->where('applies_to', FeeAppliesTo::Selected)->orderBy('position')->pluck('name', 'id')->all(),
            'calendarUrl' => $this->may(FeesPermission::SETUP) && $year !== null ? route('fees.calendar', ['school' => $school, 'year' => $year->id]) : null,
        ])->title(__('fees.setup.by_class_title'));
    }

    /**
     * One row as the table shows it.
     *
     * @return array{enrolmentId: string, name: string, admissionNo: string, plan: string, planNext: string, onDefaults: bool, period: string, kind: string, heads: list<string>, feesUrl: string}
     */
    private static function rowView(Enrolment $enrolment, FeeEnrolmentView $fees, CarbonImmutable $month, School $school): array
    {
        $plan = $fees->planAt($month);
        $next = $fees->nextPlanAfter($month);

        return [
            'enrolmentId' => $enrolment->id,
            'name' => $enrolment->student->fullName(),
            'admissionNo' => $enrolment->student->admission_no,
            'plan' => $plan === null ? '' : (string) __('fees.plan.'.$plan->value),
            'planNext' => $next === null ? '' : (string) __('fees.setup.plan_then', ['plan' => __('fees.plan.'.$next['plan']->value), 'from' => $next['from']->translatedFormat('F Y')]),
            'onDefaults' => $fees->onDefaults,
            'period' => $fees->billingFrom === null || $fees->billingTo === null ? '' : self::monthsLabel($fees->billingFrom, $fees->billingTo),
            'kind' => $fees->kind === null ? '' : (string) __('fees.period_kind.'.$fees->kind->value),
            'heads' => array_column(self::headLabels($fees->headsFrom($month)), 'label'),
            'feesUrl' => route('fees.students.show', ['school' => $school, 'student' => $enrolment->student_id]),
        ];
    }

    /**
     * @param  list<array{id: string, head: string, from: CarbonImmutable, to: ?CarbonImmutable}>  $heads
     * @return list<array{id: string, label: string, open: bool}>
     */
    private static function headLabels(array $heads): array
    {
        return array_map(fn (array $row): array => [
            'id' => $row['id'],
            'label' => $row['to'] === null
                ? __('fees.setup.head_from', ['head' => $row['head'], 'from' => $row['from']->translatedFormat('F Y')])
                : __('fees.setup.head_from_to', ['head' => $row['head'], 'from' => $row['from']->translatedFormat('F Y'), 'to' => $row['to']->translatedFormat('F Y')]),
            'open' => $row['to'] === null,
        ], $heads);
    }

    /** Resets the screen to the year and section shown (the URL's, else the first). */
    private function load(): void
    {
        $year = $this->yearModel();
        $this->year = $year->id ?? '';
        $this->section = $this->sectionModel()->id ?? '';
        $this->selected = [];
        $this->editingId = null;
        $months = $year === null ? [] : self::offeredMonths($year);
        $now = app(SchoolClock::class)->today()->startOfMonth();
        $this->fromMonth = (collect($months)->first(fn (CarbonImmutable $m): bool => ! $m->lessThan($now)) ?? $months[0] ?? null)?->toDateString() ?? '';
        $this->resetErrorBag();
    }

    private function yearModel(): ?AcademicYear
    {
        $section = Str::isUuid($this->section) ? Section::query()->whereKey($this->section)->first() : null;

        return AcademicYear::resolve($section->academic_year_id ?? ($this->year === '' ? null : $this->year));
    }

    /** The section shown: the URL's when it is one of the year's, else the year's first. */
    private function sectionModel(): ?Section
    {
        $year = $this->yearModel();
        if ($year === null) {
            return null;
        }
        $sections = Section::query()->placeableIn($year)->with('schoolClass')->get();

        return $sections->firstWhere('id', $this->section) ?? $sections->first();
    }

    /** @return array<string, string> section id => "V · A" */
    private static function sectionOptions(AcademicYear $year): array
    {
        $options = [];
        foreach (Section::query()->placeableIn($year)->with('schoolClass')->get() as $section) {
            $options[$section->id] = $section->label();
        }

        return $options;
    }

    /**
     * The chosen enrolments, each one of the section's students; else the refusal under the form.
     *
     * @return list<Enrolment>
     */
    private function chosen(Section $section): array
    {
        $chosen = array_values(array_unique(array_filter($this->selected, is_string(...))));
        if ($chosen === []) {
            throw new FieldError('form', 'fees.setup.none_selected');
        }
        $rows = [];
        foreach (FeeSetupRows::forSection($section) as $row) {
            $rows[$row['enrolment']->id] = $row['enrolment'];
        }

        return array_map(fn (string $id): Enrolment => $rows[$id] ?? throw new FieldError('form', 'fees.setup.not_found'), $chosen);
    }

    /**
     * The section's row of $enrolmentId, or 404.
     *
     * @return array{enrolment: Enrolment, fees: FeeEnrolmentView}
     */
    private function rowOf(string $enrolmentId): array
    {
        $section = $this->sectionModel();
        abort_unless($section !== null && Str::isUuid($enrolmentId), 404);

        foreach (FeeSetupRows::forSection($section) as $row) {
            if ($row['enrolment']->id === $enrolmentId) {
                return $row;
            }
        }

        abort(404);
    }

    /** @return array{enrolment: Enrolment, fees: FeeEnrolmentView} */
    private function editingRow(): array
    {
        abort_if($this->editingId === null, 404);

        return $this->rowOf($this->editingId);
    }

    /** $value as a month (`Y-m-d`), or the refusal under $field. */
    private static function month(string $value, string $field): CarbonImmutable
    {
        return FieldInput::isDate($value) ? CarbonImmutable::parse($value) : throw new FieldError($field, 'fees.setup.month_required');
    }

    /** $value as one of the months the screen offers (offeredMonths()), or the refusal under $field. */
    private function feeMonth(string $value, string $field, Section $section): CarbonImmutable
    {
        $month = self::month($value, $field);
        $months = array_map(fn (CarbonImmutable $m): string => $m->toDateString(), self::offeredMonths(AcademicYear::query()->findOrFail($section->academic_year_id)));

        return in_array($month->toDateString(), $months, true) ? $month : throw new FieldError($field, 'fees.setup.month_required');
    }

    /**
     * The year's fee months the screen offers: none before the fees start month (D53), which nothing is billed
     * before; all of them while fees have no start month.
     *
     * @return list<CarbonImmutable>
     */
    private static function offeredMonths(AcademicYear $year): array
    {
        $start = app(Settings::class)->dateOrNull(FeesStartState::START_MONTH);

        return array_values(array_filter(FeeMonths::forYear($year), fn (CarbonImmutable $month): bool => $start === null || ! $month->lessThan($start)));
    }

    /**
     * @param  list<CarbonImmutable>  $months
     * @return array<string, string> `Y-m-d` => "November 2026"
     */
    private static function monthOptions(array $months): array
    {
        $options = [];
        foreach ($months as $month) {
            $options[$month->toDateString()] = $month->translatedFormat('F Y');
        }

        return $options;
    }

    private static function monthsLabel(CarbonInterface $from, CarbonInterface $to): string
    {
        return $from->format('Y-m') === $to->format('Y-m')
            ? $from->translatedFormat('F Y')
            : __('fees.setup.months_range', ['from' => $from->translatedFormat('F Y'), 'to' => $to->translatedFormat('F Y')]);
    }
}

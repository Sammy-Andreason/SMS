<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\AssignFeeHead;
use App\Modules\Fees\Actions\EndFeeHead;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\SetBillingPeriod;
use App\Modules\Fees\Actions\SetPlanForMany;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\FeeMonths;
use App\Modules\Fees\Queries\FeeSetupRows;
use App\Modules\Fees\Support\ConcessionLabel;
use App\Modules\Fees\Support\FeeEnrolmentMonths;
use App\Modules\Fees\Support\FeeEnrolmentView;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\Fees\Support\GenerateTally;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\People\EnrolmentStatus;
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
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/fees/setup?section=`: Fee setup by class (design 7.1). A section's students (Queries\FeeSetupRows) with their
 * plan, billing period, own heads and (C6) concessions, those still on the defaults marked and, with the filter,
 * shown alone. "Set plan for selected" puts the chosen students on a plan from a fee month (SetPlanForMany); a
 * student's row opens their billing period (SetBillingPeriod) and own heads (AssignFeeHead, EndFeeHead). "Generate
 * now" generates the section's dues as of today (GenerateDues); each save above does that for its student after it
 * commits.
 *
 * Showing the screen makes nothing: a student with no fee enrolment is shown on the defaults. The Actions take the
 * People enrolment and make its fee enrolment inside their own transaction, so a refused change makes none. Every
 * student id the browser sends is checked against the section's students again. fees.enrolment.manage, re-checked
 * on every write.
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

    /** The plan for the chosen students; the school's default plan (D5) to start with. */
    public string $plan = '';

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

    /** This request's year, sections and section (not state: private, resolved once). */
    private ?AcademicYear $yearMemo = null;

    /** @var Collection<int, Section>|null */
    private ?Collection $sectionsMemo = null;

    private bool $resolved = false;

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::ENROLMENT);
        $this->plan = app(Settings::class)->string('fees.default_plan');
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

        if ($this->attempt(fn () => app(SetPlanForMany::class)->handle(
            $this->chosen($section),
            FeePlan::tryFrom($this->plan) ?? throw new FieldError('plan', 'fees.setup.plan_required'),
            $this->offeredMonth($this->fromMonth, 'from_month'),
        ), fields: ['from_month' => 'fromMonth'])) {
            $this->selected = [];
            $this->showSaved(__('fees.setup.plan_set'));
        }
    }

    /**
     * "Generate now" (design 3.7: after a schedule is published): the section's dues, as of today, one student at a
     * time (GenerateDues, a transaction each, with one run's DuesContext). A student whose charges would fall in a
     * closed month, or whom the books refuse, is counted, by reason, and the rest still run; the screen says what
     * was done. Offered only once the year has a published schedule (nothing can be priced before, ruling R-b).
     */
    public function generateNow(): void
    {
        $this->requirePermission(FeesPermission::ENROLMENT);
        $section = $this->sectionModel();
        if ($section === null) {
            return;
        }

        $today = app(SchoolClock::class)->today();
        $context = new DuesContext;
        $tally = new GenerateTally;
        foreach (FeeSetupRows::forSection($section) as $row) {
            $tally->add(app(GenerateDues::class)->attempt($row['enrolment']->id, $today, $context));
        }

        $said = [$tally->charges === 0
            ? (string) __('fees.setup.generated_nothing')
            : trans_choice('fees.setup.generated', $tally->charges, ['charges' => $tally->charges, 'total' => $tally->total->format(), 'students' => $tally->students])];
        if ($tally->noOpenMonth > 0) {
            $said[] = trans_choice('fees.setup.generated_month_closed', $tally->noOpenMonth, ['count' => $tally->noOpenMonth]);
        }
        foreach ($tally->refusedSaid as $reason => $count) {
            $said[] = trans_choice('fees.setup.generated_refused', $count, ['count' => $count, 'reason' => $reason]);
        }
        $this->showSaved(implode(' ', $said));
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
            $row['enrolment'],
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
            $row['enrolment'],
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

        $concessions = self::concessions($rows, $month);
        $shown = [];
        foreach ($rows as $row) {
            if (! $this->defaultsOnly || $row['fees']->onDefaults) {
                $shown[] = [...self::rowView($row['enrolment'], $row['fees'], $month, $school), 'concessions' => $concessions[$row['fees']->feeEnrolmentId ?? ''] ?? []];
            }
        }
        $editing = $this->editingId === null || ! isset($rows[$this->editingId]) ? null : [
            'name' => $rows[$this->editingId]['enrolment']->student->fullName(),
            'allHeads' => $rows[$this->editingId]['fees']->headLabels(),
        ];

        $sectionOptions = [];
        foreach ($this->sections() as $option) {
            $sectionOptions[$option->id] = $option->label();
        }

        return view('fees::livewire.fee-setup', [
            'yearModel' => $year,
            'yearOptions' => AcademicYear::pickerOptions(),
            'sectionOptions' => $sectionOptions,
            'sectionModel' => $section,
            'rows' => $shown,
            'editing' => $editing,
            'months' => MonthLabels::options($this->offeredMonths()),
            'hasCalendar' => $year !== null && FeeMonths::forYear($year) !== [],
            // The school's fixed last day for its pay-in-time discount, as "31 March", or null: the hint under the plan form.
            'yearlyLastDay' => ($lastDay = PlanDiscountLastDay::stored()) === null ? null : PlanDiscountLastDay::label($lastDay),
            'hasPublished' => $year !== null && (new DuesContext)->hasPublished($year->id),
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
        return [
            'enrolmentId' => $enrolment->id,
            'name' => $enrolment->student->fullName(),
            'admissionNo' => $enrolment->student->admission_no,
            'plan' => FeeEnrolmentView::planLabel($fees->planAt($month)),
            'planNext' => $fees->nextPlanLabel($month),
            'onDefaults' => $fees->onDefaults,
            'period' => $fees->periodLabel(),
            'kind' => $fees->kindLabel(),
            'heads' => array_column($fees->headLabels($fees->headsFrom($month)), 'label'),
            'feesUrl' => route('fees.students.show', ['school' => $school, 'student' => $enrolment->student_id]),
        ];
    }

    /**
     * The concessions of the rows' fee enrolments approved or waiting and not over before $month, as labels by fee
     * enrolment id ("Scholarship, 25% of Tuition", a waiting one marked so): one read.
     *
     * @param  array<string, array{enrolment: Enrolment, fees: FeeEnrolmentView}>  $rows
     * @return array<string, list<string>>
     */
    private static function concessions(array $rows, CarbonImmutable $month): array
    {
        $ids = array_values(array_filter(array_map(fn (array $row): ?string => $row['fees']->feeEnrolmentId, $rows)));
        if ($ids === []) {
            return [];
        }
        $labels = [];
        $found = FeeConcession::query()->whereIn('fee_enrolment_id', $ids)->whereIn('status', [ConcessionStatus::Submitted, ConcessionStatus::Approved])
            ->where(fn ($query) => $query->whereNull('to_month')->orWhere('to_month', '>=', $month->toDateString()))
            ->with(['type', 'head'])->orderBy('from_month')->orderBy('id')->get();
        foreach ($found as $concession) {
            $label = ConcessionLabel::of($concession);
            $labels[$concession->fee_enrolment_id][] = $concession->status === ConcessionStatus::Submitted ? (string) __('fees.concessions.waiting_label', ['concession' => $label]) : $label;
        }

        return $labels;
    }

    /** Resets the screen to the year and section shown (the URL's, else the first). */
    private function load(): void
    {
        $this->resolved = false;
        $this->year = $this->yearModel()->id ?? '';
        $this->section = $this->sectionModel()->id ?? '';
        $this->selected = [];
        $this->editingId = null;
        $now = app(SchoolClock::class)->today()->startOfMonth();
        $months = $this->offeredMonths();
        $this->fromMonth = (collect($months)->first(fn (CarbonImmutable $m): bool => ! $m->lessThan($now)) ?? $months[0] ?? null)?->toDateString() ?? '';
        $this->resetErrorBag();
    }

    /** Resolves the year (the section's, else the URL's, else current or latest) and its sections, once per request. */
    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }
        $section = Str::isUuid($this->section) ? Section::query()->whereKey($this->section)->first() : null;
        $this->yearMemo = AcademicYear::resolve($section->academic_year_id ?? ($this->year === '' ? null : $this->year));
        $this->sectionsMemo = $this->yearMemo === null ? new Collection : Section::query()->placeableIn($this->yearMemo)->with('schoolClass')->get();
        $this->resolved = true;
    }

    private function yearModel(): ?AcademicYear
    {
        $this->resolve();

        return $this->yearMemo;
    }

    /** @return Collection<int, Section> the year's sections a student may be in */
    private function sections(): Collection
    {
        $this->resolve();

        return $this->sectionsMemo ?? new Collection;
    }

    /** The section shown: the URL's when it is one of the year's, else the year's first. */
    private function sectionModel(): ?Section
    {
        return $this->sections()->firstWhere('id', $this->section) ?? $this->sections()->first();
    }

    /**
     * The chosen enrolment ids, each one of the section's students; else the refusal under the form.
     *
     * @return list<string>
     */
    private function chosen(Section $section): array
    {
        $chosen = array_values(array_unique(array_filter($this->selected, is_string(...))));
        $rows = FeeSetupRows::forSection($section);

        return array_map(fn (string $id): string => isset($rows[$id]) ? $id : throw new FieldError('form', 'fees.setup.not_found'), $chosen);
    }

    /**
     * The section's row of $enrolmentId (that one enrolment read), or 404.
     *
     * @return array{enrolment: Enrolment, fees: FeeEnrolmentView}
     */
    private function rowOf(string $enrolmentId): array
    {
        $section = $this->sectionModel();
        abort_unless($section !== null && Str::isUuid($enrolmentId), 404);
        $enrolment = Enrolment::query()->whereKey($enrolmentId)->with(['student', 'placements', 'academicYear'])->firstOrFail();
        // A void enrolment is not listed, so it is not found by its id either (it has no fees, O12).
        abort_if($enrolment->status === EnrolmentStatus::Void, 404);
        $last = $enrolment->placements->sortBy(fn ($placement): string => $placement->starts_on->toDateString())->last();
        abort_unless($last?->section_id === $section->id, 404);

        return FeeSetupRows::rows([$enrolment])[$enrolment->id];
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

    /** $value as one of the months the screen offers, or the refusal under $field. */
    private function offeredMonth(string $value, string $field): CarbonImmutable
    {
        $month = self::month($value, $field);
        $offered = array_map(fn (CarbonImmutable $m): string => $m->toDateString(), $this->offeredMonths());

        return in_array($month->toDateString(), $offered, true) ? $month : throw new FieldError($field, 'fees.setup.month_required');
    }

    /**
     * The year's fee months from the fees start month (FeeEnrolmentMonths::fromStart; the Actions hold each student
     * to their own months).
     *
     * @return list<CarbonImmutable>
     */
    private function offeredMonths(): array
    {
        $year = $this->yearModel();

        return $year === null ? [] : FeeEnrolmentMonths::fromStart(FeeMonths::forYear($year), app(Settings::class)->dateOrNull(FeesStartState::START_MONTH));
    }
}

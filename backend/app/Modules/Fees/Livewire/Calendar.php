<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\AddPlanToCalendar;
use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\RecreateFeeCalendar;
use App\Modules\Fees\Actions\SaveInstalment;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\CalendarPlans;
use App\Modules\Fees\Support\CalendarUse;
use App\Modules\Fees\Support\DefaultCalendar;
use App\Modules\Fees\Support\FeeYear;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
use App\Platform\Ui\Forms\AsksToConfirm;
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
 * `/fees/calendar?year=`: one academic year's fee calendar (design 7.1; D3, D4, ruling R4). Before it is made, the
 * twelve fee months as the default calendar would bill them, every month that starts after the academic year ends
 * marked (the pilot's January and February), with R4's two choices for those (ruling I1): each in its own month, or
 * with the instalment of the year's last month in session (December), then "Create default calendar"
 * (CreateFeeCalendar, which saves the choice as `fees.calendar.last_issue_month`). Once made: per plan its rows,
 * each row's issue and due dates editable (SaveInstalment, the public save()) until a charge uses it, and
 * "Recreate" from the template and the choice (RecreateFeeCalendar, confirmed) while no row is used, and for a plan
 * with no rows in the year (one made before quarterly existed), "Add the plan to this year" (AddPlanToCalendar,
 * confirmed; pilot plan F1.2), used or not. Below, whatever the year, the school's leaver rule (pilot plan F3.1:
 * `fees.leaver.charged_through`, the month they leave or the half-year they leave in) and its fixed last day to
 * earn a discount by paying in time (`fees.plan_discount.last_day`, a month and a day, or none), each saved with
 * SaveSetting.
 * fees.setup.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Calendar extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['issue_on' => 'issueOn', 'due_on' => 'dueOn', DefaultCalendar::LAST_ISSUE_MONTH => 'lastIssueMonth', LeaverChargedThrough::SETTING => 'leaverChargedThrough', PlanDiscountLastDay::SETTING => 'lastDayDay'];

    /** The year shown: URL state, checked against the school's own years. */
    #[Url]
    public string $year = '';

    /** The choice for the months after the year ends: '' bills each in its own month, else a calendar month 1 to 12. */
    public string $lastIssueMonth = '';

    /** The row whose dates are being edited. Set only by edit(). */
    #[Locked]
    public ?string $editingId = null;

    public string $issueOn = '';

    public string $dueOn = '';

    /** How far a student who leaves is charged (`fees.leaver.charged_through`, pilot plan F3.1): the school's, every year. */
    public string $leaverChargedThrough = '';

    /**
     * The school's fixed last day to earn a discount by paying in time (`fees.plan_discount.last_day`): its month, '01'
     * to '12', or '' for none, and its day of the month as typed.
     */
    public string $lastDayMonth = '';

    public string $lastDayDay = '';

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $this->load();
        $this->leaverChargedThrough = app(Settings::class)->string(LeaverChargedThrough::SETTING);
        [$this->lastDayMonth, $day] = explode('-', PlanDiscountLastDay::stored() ?? '-');
        $this->lastDayDay = $day === '' ? '' : (string) (int) $day;
    }

    /** Saves the fixed last day, or none when no month is chosen (SaveSetting checks the value and fees.setup.manage). */
    public function saveLastDay(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $value = $this->lastDayMonth === '' ? '' : $this->lastDayMonth.'-'.str_pad(trim($this->lastDayDay), 2, '0', STR_PAD_LEFT);

        if ($this->attempt(fn () => app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, $value), fields: self::FIELDS)) {
            if ($value === '') {
                $this->lastDayDay = '';
            }
            $this->showSaved(__('fees.calendar.last_day.saved'));
        }
    }

    /** Saves the leaver rule (SaveSetting checks the value and fees.setup.manage). */
    public function saveLeaverRule(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        if ($this->attempt(fn () => app(SaveSetting::class)->handle(LeaverChargedThrough::SETTING, $this->leaverChargedThrough), fields: self::FIELDS)) {
            $this->showSaved(__('fees.calendar.leaver.saved'));
        }
    }

    public function updatedYear(): void
    {
        $this->load();
    }

    public function create(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $year = $this->yearModel();

        if ($year !== null && $this->attempt(fn () => app(CreateFeeCalendar::class)->handle($year, $this->choice($year)), fields: self::FIELDS)) {
            $this->load();
            $this->showSaved(__('fees.calendar.created'));
        }
    }

    public function askRecreate(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        // The recreate confirm dialog (Platform\Ui\Forms\AsksToConfirm): recreate() needs it open.
        $this->ask('recreate');
    }

    public function recreate(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        // Only from the confirm dialog.
        if ($this->asked('recreate') === null) {
            return;
        }
        $this->stopAsking();
        $year = $this->yearModel();

        if ($year !== null && $this->attempt(fn () => app(RecreateFeeCalendar::class)->handle($year, $this->choice($year)), fields: self::FIELDS)) {
            $this->load();
            $this->showSaved(__('fees.calendar.recreated'));
        }
    }

    /** Opens the confirm dialog for adding $plan's rows to the year shown (a plan with none there). */
    public function askAddPlan(string $plan): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        abort_if(FeePlan::tryFrom($plan) === null, 404);
        $this->ask('add-plan', $plan);
    }

    /** Adds the plan the dialog was opened for (AddPlanToCalendar); only from the confirm dialog. */
    public function addPlan(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        $plan = FeePlan::tryFrom((string) $this->asked('add-plan'));
        if ($plan === null) {
            return;
        }
        $this->stopAsking();
        $year = $this->yearModel();

        if ($year !== null && $this->attempt(fn () => app(AddPlanToCalendar::class)->handle($year, $plan), fields: self::FIELDS)) {
            $this->load();
            $this->showSaved(__('fees.calendar.plan_added', ['plan' => CalendarPlans::name($plan)]));
        }
    }

    public function edit(string $id): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $row = $this->rowOf($id);
        $this->resetErrorBag();
        $this->editingId = $row->id;
        $this->issueOn = $row->issue_on->toDateString();
        $this->dueOn = $row->due_on->toDateString();
    }

    public function cancelEdit(): void
    {
        $this->editingId = null;
        $this->resetErrorBag();
    }

    /** Saves the dates of the row being edited. */
    public function save(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        if ($this->editingId === null) {
            return;
        }
        $row = $this->rowOf($this->editingId);

        if ($this->attempt(fn () => app(SaveInstalment::class)->handle(
            $row,
            FieldInput::isDate($this->issueOn) ? CarbonImmutable::parse($this->issueOn) : throw new FieldError('issue_on', 'fees.calendar.date_required'),
            FieldInput::isDate($this->dueOn) ? CarbonImmutable::parse($this->dueOn) : throw new FieldError('due_on', 'fees.calendar.date_required'),
        ), fields: self::FIELDS)) {
            $this->editingId = null;
            $this->showSaved(__('fees.calendar.saved'));
        }
    }

    public function render(): View
    {
        $year = $this->yearModel();
        $rows = $year === null ? [] : FeePlanInstalment::query()->where('academic_year_id', $year->id)->orderBy('seq')->get()->all();
        $used = $year === null ? [] : app(CalendarUse::class)->usedRowIds($year);

        $plans = [];
        foreach (Options::fromEnum(FeePlan::class, 'fees.plan.') as $plan => $label) {
            $plans[$plan] = ['value' => $plan, 'label' => $label, 'name' => CalendarPlans::name(FeePlan::from($plan)), 'rows' => []];
        }
        foreach ($rows as $row) {
            $plans[$row->plan->value]['rows'][] = [
                'id' => $row->id,
                'seq' => $row->seq,
                'months' => MonthLabels::range($row->covers_from, $row->covers_to),
                'issue' => $row->issue_on->translatedFormat('j M Y'),
                'due' => $row->due_on->translatedFormat('j M Y'),
                'used' => in_array($row->id, $used, true),
            ];
        }

        $preview = $year !== null && $rows === [] ? self::preview($year, $this->previewChoice()) : [];

        return view('fees::livewire.calendar', [
            'yearModel' => $year,
            'yearOptions' => AcademicYear::pickerOptions(),
            'made' => $rows !== [],
            'used' => $used !== [],
            'plans' => $plans,
            'preview' => $preview,
            'choices' => $year === null ? [] : self::choices($year),
            'endsOn' => $year?->ends_on->translatedFormat('j F Y'),
            'leaverChoices' => Options::fromEnum(LeaverChargedThrough::class, 'fees.calendar.leaver.'),
            'lastDayMonths' => self::monthNames(),
            // Under the half-year rule, a year whose calendar is made with no half-yearly rows charges by the month.
            'noHalfYears' => $year !== null && $rows !== [] && app(Settings::class)->fresh(LeaverChargedThrough::SETTING)->string(LeaverChargedThrough::SETTING) === LeaverChargedThrough::HalfYear->value
                && ! in_array(FeePlan::HalfYearly, array_map(fn (FeePlanInstalment $row): FeePlan => $row->plan, $rows), true),
        ])->title(__('fees.calendar.title'));
    }

    /** @return array<int|string, string> '01' to '12' => the month's name (PHP keeps '10' to '12' as integers) */
    private static function monthNames(): array
    {
        $names = [];
        foreach (range(1, 12) as $month) {
            $names[sprintf('%02d', $month)] = CarbonImmutable::parse(sprintf('2026-%02d-01', $month))->translatedFormat('F');
        }

        return $names;
    }

    /**
     * The monthly rows the default calendar would write with $lastIssueMonth, each fee month marked when it starts
     * after the year ends.
     *
     * @return list<array{month: string, after: bool, issue: string, due: string}>
     */
    private static function preview(AcademicYear $year, ?int $lastIssueMonth): array
    {
        $preview = [];
        foreach (DefaultCalendar::rows($year, $lastIssueMonth) as $row) {
            if ($row['plan'] === FeePlan::Monthly) {
                $preview[] = [
                    'month' => $row['covers_from']->translatedFormat('F Y'),
                    'after' => DefaultCalendar::startsAfterYearEnds($year, $row['covers_from']),
                    'issue' => $row['issue_on']->translatedFormat('j F Y'),
                    'due' => $row['due_on']->translatedFormat('j F Y'),
                ];
            }
        }

        return $preview;
    }

    /** Resets the screen to the year shown (the URL's, else current, else latest) and the stored choice, if offered. */
    private function load(): void
    {
        $year = $this->yearModel();
        $this->year = $year->id ?? '';
        $this->editingId = null;
        $this->stopAsking();
        // The school's stored choice, when it is one this year offers; else each month in its own (the setting is
        // the school's, and another year may end in another month).
        $month = (string) app(Settings::class)->intOrNull(DefaultCalendar::LAST_ISSUE_MONTH);
        $this->lastIssueMonth = $year !== null && $month !== '' && array_key_exists($month, self::choices($year)) ? $month : '';
    }

    private function yearModel(): ?AcademicYear
    {
        return AcademicYear::resolve($this->year === '' ? null : $this->year);
    }

    /**
     * The choice as the Actions take it: null (each month in its own), or the calendar month of the year's last fee
     * month in session, the only other one offered (ruling I1); anything else is refused under the choice.
     */
    private function choice(AcademicYear $year): ?int
    {
        if ($this->lastIssueMonth === '') {
            return null;
        }
        $last = self::lastMonthInSession($year);

        return $last !== null && $this->lastIssueMonth === (string) $last->month
            ? $last->month
            : throw new FieldError(DefaultCalendar::LAST_ISSUE_MONTH, 'settings.invalid');
    }

    /** The fee month that holds the year's last day, when a fee month starts after it; else null (no choice). */
    private static function lastMonthInSession(AcademicYear $year): ?CarbonImmutable
    {
        return DefaultCalendar::startsAfterYearEnds($year, FeeYear::firstMonth($year)->addMonths(FeeYear::MONTHS - 1))
            ? CarbonImmutable::parse($year->ends_on->toDateString())->startOfMonth()
            : null;
    }

    /** The choice the preview follows: a month offered, else the default. */
    private function previewChoice(): ?int
    {
        return ctype_digit($this->lastIssueMonth) ? (int) $this->lastIssueMonth : null;
    }

    /** The year's row $id, or 404. */
    private function rowOf(string $id): FeePlanInstalment
    {
        $year = $this->yearModel();
        abort_unless($year !== null && Str::isUuid($id), 404);

        return FeePlanInstalment::query()->where('academic_year_id', $year->id)->whereKey($id)->firstOrFail();
    }

    /**
     * The two choices for the months after the year ends (ruling I1, R4): each in its own month, or with the
     * instalment of the year's last month in session (December for the pilot). None when no month falls after it.
     *
     * @return array<int|string, string> setting value => label
     */
    private static function choices(AcademicYear $year): array
    {
        $last = self::lastMonthInSession($year);

        return $last === null ? [] : [
            '' => __('fees.calendar.own_month'),
            (string) $last->month => __('fees.calendar.with_month', ['month' => $last->translatedFormat('F Y')]),
        ];
    }
}

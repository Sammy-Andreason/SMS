<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\RecreateFeeCalendar;
use App\Modules\Fees\Actions\SaveInstalment;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Support\CalendarUse;
use App\Modules\Fees\Support\DefaultCalendar;
use App\Modules\Fees\Support\FeeYear;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Settings;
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
 * `/fees/calendar?year=`: one academic year's fee calendar (design 7.1; D3, D4, ruling R4). Before it is made, the
 * twelve fee months as the default calendar would bill them, every month that starts after the academic year ends
 * marked (the pilot's January and February), with the choice of billing those with the instalment of an earlier
 * month (`fees.calendar.last_issue_month`, saved through SaveSetting), then "Create default calendar"
 * (CreateFeeCalendar). Once made: per plan its rows, each row's issue and due dates editable (SaveInstalment, the
 * public save()) until a charge uses it, and "Recreate" from the template and the choice (RecreateFeeCalendar,
 * confirmed) while no row is used. fees.setup.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Calendar extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['issue_on' => 'issueOn', 'due_on' => 'dueOn', DefaultCalendar::LAST_ISSUE_MONTH => 'lastIssueMonth'];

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

    /** Whether the recreate confirm dialog is open. Set only by askRecreate(); recreate() needs it. */
    public bool $confirmingRecreate = false;

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $this->load();
    }

    public function updatedYear(): void
    {
        $this->load();
    }

    public function create(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $year = $this->yearModel();

        if ($year !== null && $this->attempt(function () use ($year): void {
            $this->saveChoice();
            app(CreateFeeCalendar::class)->handle($year);
        }, fields: self::FIELDS)) {
            $this->load();
            $this->showSaved(__('fees.calendar.created'));
        }
    }

    public function askRecreate(): void
    {
        $this->requirePermission(FeesPermission::SETUP);
        $this->confirmingRecreate = true;
    }

    public function cancelRecreate(): void
    {
        $this->confirmingRecreate = false;
    }

    public function recreate(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        // Only from the confirm dialog.
        if (! $this->confirmingRecreate) {
            return;
        }
        $this->confirmingRecreate = false;
        $year = $this->yearModel();

        if ($year !== null && $this->attempt(function () use ($year): void {
            $this->saveChoice();
            app(RecreateFeeCalendar::class)->handle($year);
        }, fields: self::FIELDS)) {
            $this->load();
            $this->showSaved(__('fees.calendar.recreated'));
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
        $use = app(CalendarUse::class);
        $choice = $this->choice();

        $plans = [];
        foreach (Options::fromEnum(FeePlan::class, 'fees.plan.') as $plan => $label) {
            $plans[$plan] = ['label' => $label, 'rows' => []];
        }
        foreach ($rows as $row) {
            $plans[$row->plan->value]['rows'][] = [
                'id' => $row->id,
                'seq' => $row->seq,
                'months' => self::monthsLabel($row->covers_from, $row->covers_to),
                'issue' => $row->issue_on->translatedFormat('j M Y'),
                'due' => $row->due_on->translatedFormat('j M Y'),
                'used' => $use->rowIsUsed($row),
            ];
        }

        $after = $year === null ? [] : array_map(fn (CarbonImmutable $month): string => $month->toDateString(), DefaultCalendar::monthsAfterYearEnds($year));
        $preview = [];
        foreach ($year === null || $rows !== [] ? [] : DefaultCalendar::rows($year, $choice) as $row) {
            if ($row['plan'] === FeePlan::Monthly) {
                $preview[] = [
                    'month' => $row['covers_from']->translatedFormat('F Y'),
                    'after' => in_array($row['covers_from']->toDateString(), $after, true),
                    'issue' => $row['issue_on']->translatedFormat('j F Y'),
                    'due' => $row['due_on']->translatedFormat('j F Y'),
                ];
            }
        }

        return view('fees::livewire.calendar', [
            'yearModel' => $year,
            'yearOptions' => AcademicYear::pickerOptions(),
            'made' => $rows !== [],
            'used' => $year !== null && $use->yearIsUsed($year),
            'plans' => $plans,
            'preview' => $preview,
            'hasAfter' => $after !== [],
            'choices' => $year === null ? [] : self::choices($year, $after),
            'endsOn' => $year?->ends_on->translatedFormat('j F Y'),
        ])->title(__('fees.calendar.title'));
    }

    /** Resets the screen to the year shown (the URL's, else current, else latest) and the stored choice. */
    private function load(): void
    {
        $year = $this->yearModel();
        $this->year = $year->id ?? '';
        $this->editingId = null;
        $this->confirmingRecreate = false;
        $this->resetErrorBag();
        $month = app(Settings::class)->intOrNull(DefaultCalendar::LAST_ISSUE_MONTH);
        $this->lastIssueMonth = $month === null ? '' : (string) $month;
    }

    private function yearModel(): ?AcademicYear
    {
        return AcademicYear::resolve($this->year === '' ? null : $this->year);
    }

    /** The choice as the setting holds it: null, or a calendar month 1 to 12 (anything else is the Action's to refuse). */
    private function choice(): ?int
    {
        return $this->lastIssueMonth === '' ? null : (int) $this->lastIssueMonth;
    }

    /**
     * Saves the choice, when it differs from the stored one, before the calendar is written from it (SaveSetting
     * refuses a month outside 1 to 12).
     */
    private function saveChoice(): void
    {
        $typed = trim($this->lastIssueMonth);
        $month = $typed === '' ? null : (ctype_digit($typed) ? (int) $typed : throw new FieldError(DefaultCalendar::LAST_ISSUE_MONTH, 'settings.invalid'));
        if ($month !== app(Settings::class)->intOrNull(DefaultCalendar::LAST_ISSUE_MONTH)) {
            app(SaveSetting::class)->handle(DefaultCalendar::LAST_ISSUE_MONTH, $month);
        }
    }

    /** The year's row $id, or 404. */
    private function rowOf(string $id): FeePlanInstalment
    {
        $year = $this->yearModel();
        abort_unless($year !== null && Str::isUuid($id), 404);

        return FeePlanInstalment::query()->where('academic_year_id', $year->id)->whereKey($id)->firstOrFail();
    }

    /**
     * The choices for the months after the year ends: each in its own month, or with the instalment of a fee month
     * the year is still running in.
     *
     * @param  list<string>  $after  the fee months after the year ends (Y-m-d)
     * @return array<int|string, string> setting value => label
     */
    private static function choices(AcademicYear $year, array $after): array
    {
        $choices = ['' => __('fees.calendar.own_month')];
        foreach (FeeYear::months($year) as $month) {
            if (! in_array($month->toDateString(), $after, true)) {
                $choices[(string) $month->month] = __('fees.calendar.with_month', ['month' => $month->translatedFormat('F Y')]);
            }
        }

        return $choices;
    }

    private static function monthsLabel(CarbonInterface $from, CarbonInterface $to): string
    {
        return $from->format('Y-m') === $to->format('Y-m')
            ? $from->translatedFormat('F Y')
            : __('fees.calendar.months_range', ['from' => $from->translatedFormat('F Y'), 'to' => $to->translatedFormat('F Y')]);
    }
}

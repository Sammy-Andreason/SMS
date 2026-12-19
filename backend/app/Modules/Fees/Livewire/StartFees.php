<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Support\DefaultPlanGuard;
use App\Modules\Fees\Support\FeesStartState;
use App\Platform\Http\FieldInput;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/start`: the page that switches fees on (switch.startRoute, plan note N1), linked from Books setup's done
 * page. Until Books setup is complete it says so and links there. Then it asks the fees start month (D53; the
 * switch-over month by default, offered from it to twelve months on) and whether opening arrears get reminders, and
 * SwitchFeesOn seeds the template and switches fees on. Once started it shows what was set and lets the start month
 * be corrected until it is frozen (ruling C1), and the default plan a new student is billed on (D5; pilot browser test,
 * minor 21: no screen set it), saved through SaveSetting, whose guard refuses a plan a running year's calendar lacks.
 * fees.setup.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class StartFees extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    private const int MONTHS_OFFERED = 12;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['start_month' => 'startMonth'];

    /** The start month as the select sends it (Y-m-d, a first of month). */
    public string $startMonth = '';

    public bool $remindOpeningArrears = false;

    /** The default plan as the select sends it (a FeePlan value, checked by SaveSetting). */
    public string $defaultPlan = '';

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        $state = app(FeesStartState::class);
        $this->startMonth = ($state->startMonth() ?? $state->switchOverDate()?->startOfMonth())?->toDateString() ?? '';
        $this->remindOpeningArrears = app(Settings::class)->bool(FeesStartState::OPENING_ARREARS_REMINDERS);
        $this->defaultPlan = app(Settings::class)->string(DefaultPlanGuard::KEY);
    }

    /** Saves the default plan (once fees are started); a refusal shows under the select. */
    public function saveDefaultPlan(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        if ($this->attempt(fn () => app(SaveSetting::class)->handle(DefaultPlanGuard::KEY, $this->defaultPlan), fields: [DefaultPlanGuard::KEY => 'defaultPlan'])) {
            $this->showSaved(__('fees.start.default_plan_saved'));
        }
    }

    public function save(): void
    {
        $this->requirePermission(FeesPermission::SETUP);

        $done = $this->attempt(fn () => app(SwitchFeesOn::class)->handle(
            FieldInput::isDate($this->startMonth) ? CarbonImmutable::parse($this->startMonth) : null,
            $this->remindOpeningArrears,
        ), fields: self::FIELDS);

        if ($done) {
            $this->finishSave(__('fees.start.saved'), 'fees.start');
        }
    }

    public function render(): View
    {
        $state = app(FeesStartState::class);
        $modules = app(SchoolModules::class);
        $switchOver = $state->switchOverDate();
        $startMonth = $state->startMonth();

        return view('fees::livewire.start-fees', [
            'booksReady' => $switchOver !== null,
            'booksUrl' => $this->may('ledger.setup.manage') ? route('ledger.books.setup', ['school' => app(CurrentSchool::class)->require()]) : null,
            'switchOver' => $switchOver?->translatedFormat('j F Y'),
            'started' => $startMonth?->translatedFormat('F Y'),
            'feesOn' => $modules->isOn('fees'),
            'ledgerOn' => $modules->isOn('ledger'),
            'frozen' => $state->isFrozen(),
            'months' => $switchOver === null ? [] : self::months($switchOver, $startMonth),
            'plans' => array_combine(array_column(FeePlan::cases(), 'value'), array_map(fn (FeePlan $plan): string => (string) __('fees.plan.'.$plan->value), FeePlan::cases())),
        ])->title(__('fees.start.title'));
    }

    /**
     * The switch-over month and the next MONTHS_OFFERED, and the one already set if later.
     *
     * @return array<string, string> Y-m-d => its month's name
     */
    private static function months(CarbonImmutable $switchOver, ?CarbonImmutable $set): array
    {
        $months = [];
        foreach (range(0, self::MONTHS_OFFERED) as $offset) {
            $month = $switchOver->startOfMonth()->addMonths($offset);
            $months[$month->toDateString()] = $month->translatedFormat('F Y');
        }
        if ($set !== null) {
            $months[$set->toDateString()] ??= $set->translatedFormat('F Y');
        }

        return $months;
    }
}

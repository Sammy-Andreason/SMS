<?php

declare(strict_types=1);

namespace App\Modules\Leave\Livewire\Types;

use App\Modules\Leave\Actions\SaveLeaveType;
use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\Options;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/leave/types/create` and `/leave/types/{type}/edit`: a leave type's name, paid or not and how its days are
 * counted, and its policy for this leave year or the next (days a year, carry-forward and its cap). The year shown
 * first is this one, or the next once this year's leave was granted (its policy is then fixed, T14). The fields show
 * the policy in force for the year chosen. leave.types.manage, checked on every request. A save after the leave year
 * start changed is refused, as the years were worked out on the old one (T212).
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public ?string $recordId = null;

    /** Whether this leave year's policy of the type was already used by a year opening. */
    #[Locked]
    public bool $thisYearOpened = false;

    /** The leave year start the years were worked out on: a save after it changed is refused (T212). */
    #[Locked]
    public int $startMonth = 1;

    public string $name = '';

    public bool $isPaid = true;

    public string $counting = 'school_days';

    public string $yearlyDays = '';

    public bool $carriesForward = false;

    public string $carryForwardCap = '';

    public string $effectiveYear = '';

    public function mount(?LeaveType $type = null): void
    {
        $this->requirePermission(LeavePermission::TYPES_MANAGE);
        $policies = app(LeavePolicies::class);
        $year = $policies->currentYear();
        $this->startMonth = $policies->startMonth();
        $this->effectiveYear = (string) $year;

        if (! $type?->exists) {
            return;
        }

        $this->recordId = $type->id;
        $this->name = $type->name;
        $this->isPaid = $type->is_paid;
        $this->counting = $type->counting->value;

        $this->thisYearOpened = $policies->isOpened($type, $year);
        if ($this->thisYearOpened) {
            $this->effectiveYear = (string) ($year + 1);
        }
        $this->fill(self::fields($policies->for($type, (int) $this->effectiveYear)));
    }

    /** The year chosen changed: the fields show the policy in force then. */
    public function updatedEffectiveYear(): void
    {
        $this->requirePermission(LeavePermission::TYPES_MANAGE);
        $type = $this->recordId === null ? null : LeaveType::query()->whereKey($this->recordId)->firstOrFail();
        if ($type !== null && preg_match('/^\d{4}$/', $this->effectiveYear) === 1) {
            $this->fill(self::fields(app(LeavePolicies::class)->for($type, (int) $this->effectiveYear)));
        }
    }

    public function save(): void
    {
        $this->requirePermission(LeavePermission::TYPES_MANAGE);
        $type = $this->recordId === null ? null : LeaveType::query()->whereKey($this->recordId)->firstOrFail();

        $saved = $this->handleFieldErrors(fn (): LeaveType => app(SaveLeaveType::class)->handle($type, [
            'name' => $this->name, 'is_paid' => $this->isPaid, 'counting' => $this->counting,
            'yearly_days' => $this->yearlyDays, 'carries_forward' => $this->carriesForward,
            'carry_forward_cap' => $this->carriesForward ? $this->carryForwardCap : null,
            'effective_year' => $this->effectiveYear, 'start_month' => $this->startMonth,
        ]));

        if ($saved !== null) {
            $this->finishSave(__('leave.types.saved', ['name' => $saved->name]), 'leave.types');
        }
    }

    public function render(): View
    {
        $title = $this->recordId === null ? __('leave.types.add') : __('leave.types.edit', ['name' => $this->name]);
        $year = app(LeavePolicies::class)->currentYear();

        return view('leave::livewire.type-form', [
            'title' => $title,
            'backUrl' => route('leave.types', ['school' => app(CurrentSchool::class)->require()]),
            'countingOptions' => Options::fromEnum(LeaveCounting::class, 'leave.counting.'),
            'yearOptions' => [
                (string) $year => __('leave.policy.this_year', ['year' => self::yearName($year)]),
                (string) ($year + 1) => __('leave.policy.next_year', ['year' => self::yearName($year + 1)]),
            ],
        ])->title($title);
    }

    /** A leave year as its people say it: "2027", or "2027-28" when it does not start in January. */
    private static function yearName(int $year): string
    {
        return app(LeavePolicies::class)->startMonth() === 1 ? (string) $year : $year.'-'.substr((string) ($year + 1), 2);
    }

    /** @return array{yearlyDays: string, carriesForward: bool, carryForwardCap: string} */
    private static function fields(?LeavePolicyVersion $policy): array
    {
        return [
            'yearlyDays' => $policy === null ? '' : (string) $policy->yearly_days,
            'carriesForward' => $policy !== null && $policy->carries_forward,
            'carryForwardCap' => $policy?->carry_forward_cap === null ? '' : (string) $policy->carry_forward_cap,
        ];
    }
}

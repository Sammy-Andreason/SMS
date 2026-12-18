<?php

declare(strict_types=1);

namespace App\Modules\Leave\Livewire\Types;

use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\Actions\RestoreLeaveType;
use App\Modules\Leave\Actions\SaveLeaveYearStart;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\StartingLeaveTypes;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/leave/types`: the school's leave types in their order, each paid or not, how its days are counted, its days this
 * leave year and its carry-forward, archived ones under the filter, with Archive and Restore; and the month the
 * leave year starts, with its own save (saveYearStart) until leave was first granted, then as fixed text (browser test
 * M8: SaveLeaveYearStart refuses it from then). Opening it seeds the starting types once
 * (StartingLeaveTypes, T50), for a holder of leave.types.manage only. The route needs it; Archive, Restore and the
 * year start's save check it again on every request.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithDataTable;

    public string $yearStartMonth = '';

    /** @var array<string, LeavePolicyVersion|null> type id => this year's policy, read once per request */
    private array $policies = [];

    public function mount(): void
    {
        // The route (and Livewire's re-check of it on every update) keeps the page to leave.types.manage, as for the
        // other setup lists; the write here is the seeding, so only a holder seeds.
        if ($this->may(LeavePermission::TYPES_MANAGE)) {
            app(StartingLeaveTypes::class)->seedIfNone();
        }
        $this->yearStartMonth = (string) app(LeavePolicies::class)->startMonth();
    }

    public function saveYearStart(): void
    {
        $this->requirePermission(LeavePermission::TYPES_MANAGE);
        $typed = trim($this->yearStartMonth);
        $month = preg_match('/^\d{1,2}$/', $typed) === 1 ? (int) $typed : 0;

        if ($this->attempt(fn () => app(SaveLeaveYearStart::class)->handle($month), fields: ['year_start_month' => 'yearStartMonth', 'month' => 'yearStartMonth'])) {
            $this->policies = [];
            $this->showSaved(__('leave.year_start.saved'));
        }
    }

    /** @return Builder<LeaveType> */
    protected function query(): Builder
    {
        return LeaveType::query();
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['position', 'asc'];
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('name', 'leave.types.name')->sortable()->searchable()
                ->link(fn (LeaveType $row): string => route('leave.types.edit', ['school' => $school, 'type' => $row])),
            Column::make('is_paid', 'leave.types.paid')
                ->format(fn (LeaveType $row): string => __($row->is_paid ? 'leave.types.paid_yes' : 'leave.types.paid_no')),
            Column::make('counting', 'leave.types.counting')
                ->format(fn (LeaveType $row): string => __('leave.counting.'.$row->counting->value)),
            Column::make('yearly_days', 'leave.types.yearly_days')
                ->format(fn (LeaveType $row): string => ($policy = $this->policyOf($row)) === null ? __('leave.types.not_set') : LeaveDays::label($policy->yearly_days)),
            Column::make('carry_forward', 'leave.types.carry_forward')
                ->format(fn (LeaveType $row): string => self::carryForward($this->policyOf($row))),
            Column::archivedStatus('leave.types.status', 'leave.types.status_active', 'leave.types.status_archived'),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        // In use by default: archived types are under the filter.
        return [SelectFilter::archived('leave.types.status', 'leave.types.status_active', 'leave.types.status_archived')->default('active')];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return RowAction::archivePair(
            LeavePermission::TYPES_MANAGE,
            'leave.types',
            fn (LeaveType $row, ?string $reason) => app(ArchiveLeaveType::class)->handle($row, $reason),
            fn (LeaveType $row, ?string $reason) => app(RestoreLeaveType::class)->handle($row, $reason),
        );
    }

    public function render(): View
    {
        $months = [];
        foreach (range(1, 12) as $month) {
            $months[(string) $month] = CarbonImmutable::createStrict(2000, $month, 1)->translatedFormat('F');
        }

        $policies = app(LeavePolicies::class);

        return view('leave::livewire.types', [
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor(LeavePermission::TYPES_MANAGE, 'leave.types.create'),
            'months' => $months,
            // Once leave was granted the month can no longer change: it is shown, not offered.
            'fixedStart' => $policies->everOpened() ? $months[(string) $policies->startMonth()] : null,
        ])->title(__('leave.types.title'));
    }

    private function policyOf(LeaveType $type): ?LeavePolicyVersion
    {
        if (! array_key_exists($type->id, $this->policies)) {
            $policies = app(LeavePolicies::class);
            $this->policies[$type->id] = $policies->for($type, $policies->currentYear());
        }

        return $this->policies[$type->id];
    }

    private static function carryForward(?LeavePolicyVersion $policy): string
    {
        return match (true) {
            $policy === null || ! $policy->carries_forward => __('leave.types.carry_no'),
            $policy->carry_forward_cap === null => __('leave.types.carry_no_cap'),
            default => __('leave.types.carry_up_to', ['days' => LeaveDays::label($policy->carry_forward_cap)]),
        };
    }
}

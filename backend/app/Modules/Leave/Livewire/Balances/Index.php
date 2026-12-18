<?php

declare(strict_types=1);

namespace App\Modules\Leave\Livewire\Balances;

use App\Modules\Leave\Actions\GrantLeaveYear;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeaveBalance;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\LeaveYear;
use App\Modules\People\Models\Staff;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/leave/balances` (plan L2; leave.balance.view_all, checked on every request): every staff member not archived, by
 * name (each linking to their balances, T54), one column per leave type in use with the days available (the balance
 * less the waiting requests) and the balance, for the leave year chosen (the current one, or one opened before).
 * "Grant now" (leave.types.manage only, behind a confirm dialog) opens the current leave year for everyone
 * (GrantLeaveYear): a school's first opening is this deliberate step (T21). A year a person's type has closed for (the
 * year after it opened for them) shows what they had and what became of it: taken, carried forward, lapsed (browser
 * test M4), not "0 of 0". Each year is named with its dates (M7). Opening the screen writes nothing.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission, WithDataTable;

    #[Url]
    public string $year = '';

    /** @var array<string, array<string, LeaveBalance>> this request's page: staff id => type id => balance */
    private array $pageBalances = [];

    /** @var list<LeaveType>|null this request's types in use */
    private ?array $types = null;

    /** @var array<string, true> this request's page: "staff id|type id" of each balance whose year has closed */
    private array $pageClosed = [];

    public function boot(): void
    {
        $this->requirePermission(LeavePermission::BALANCE_VIEW_ALL);
    }

    public function mount(): void
    {
        $this->year = (string) $this->shownYear();
    }

    /** Opens the Grant now dialog. */
    public function askGrant(): void
    {
        $this->requirePermission(LeavePermission::TYPES_MANAGE);
        $this->ask('grant');
    }

    /** The dialog's confirm: opens the current leave year for everyone; a refusal shows above the list. */
    public function confirmGrant(): void
    {
        $this->requirePermission(LeavePermission::TYPES_MANAGE);
        if ($this->asked('grant') === null) {
            return;
        }

        $this->stopAsking();
        $year = $this->handleFieldErrors(fn (): int => app(GrantLeaveYear::class)->handle());
        if ($year !== null) {
            $this->year = (string) $year;
            $this->types = null;
            $this->showSaved(__('leave.balances.granted', ['year' => LeaveYear::name($year, app(LeavePolicies::class)->startMonth())]));
        }
    }

    /** @return Builder<Staff> */
    protected function query(): Builder
    {
        return Staff::query()->active();
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['name', 'asc'];
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $columns = [
            Column::make('name', 'leave.balances.name')->sortable()->searchable()
                ->link(fn (Staff $row): string => route('leave.staff', ['school' => $school, 'staff' => $row, 'year' => $this->shownYear()])),
        ];

        foreach ($this->types() as $index => $type) {
            $columns[] = Column::make('type_'.$index, $type->name)
                ->format(fn (Staff $row): string => self::cell($this->pageBalances[$row->id][$type->id] ?? null, isset($this->pageClosed[$row->id.'|'.$type->id])));
        }

        return $columns;
    }

    public function render(LeaveBalances $balances): View
    {
        $year = $this->shownYear();
        $table = $this->table();
        $ids = [];
        foreach ($table->rows as $row) {
            $ids[] = $row instanceof Staff ? $row->id : throw new \LogicException('The balances list shows staff only.');
        }
        $this->pageBalances = [];
        foreach ($balances->many($ids, $year) as $staffId => $list) {
            foreach ($list as $balance) {
                $this->pageBalances[$staffId][$balance->typeId] = $balance;
            }
        }
        // A year is closed for a person's type once the year after it opened for them (LeavePolicies::isClosedFor),
        // read for the whole page at once.
        $this->pageClosed = [];
        foreach (LeaveYearOpening::query()->whereIn('staff_id', $ids)->where('leave_year', $year + 1)->get(['staff_id', 'leave_type_id']) as $opening) {
            $this->pageClosed[$opening->staff_id.'|'.$opening->leave_type_id] = true;
        }
        $policies = app(LeavePolicies::class);
        $startMonth = $policies->startMonth();

        return view('leave::livewire.balances', [
            'table' => $table,
            'years' => LeaveYear::options($policies->shownYears(), $startMonth),
            'mayGrant' => $this->may(LeavePermission::TYPES_MANAGE),
            'neverGranted' => ! $policies->everOpened(),
            'currentYear' => LeaveYear::name($policies->currentYear(), $startMonth),
            'closedYear' => $year < $policies->currentYear() ? LeaveYear::name($year, $startMonth) : null,
        ])->title(__('leave.balances.title'));
    }

    /** The year shown: the one chosen when it is offered, else the current leave year. */
    private function shownYear(): int
    {
        $policies = app(LeavePolicies::class);

        return preg_match('/^\d{4}$/', $this->year) === 1 && in_array((int) $this->year, $policies->shownYears(), true) ? (int) $this->year : $policies->currentYear();
    }

    /** @return list<LeaveType> */
    private function types(): array
    {
        return $this->types ??= array_values(LeaveType::query()->whereNull('archived_at')->orderBy('position')->orderBy('name')->get()->all());
    }

    /** A balance as the list shows it; one whose year has closed ($closed) as what was had and what became of it. */
    private static function cell(?LeaveBalance $balance, bool $closed): string
    {
        return match (true) {
            $balance === null || ! $balance->opened => __('leave.balances.not_granted'),
            $closed => __('leave.balances.closed_cell', [
                'had' => LeaveDays::number($balance->granted + $balance->carriedForward + $balance->adjusted),
                'taken' => LeaveDays::number($balance->taken),
                'carried' => LeaveDays::number($balance->carriedOut),
                'lapsed' => LeaveDays::number($balance->lapsed),
            ]),
            default => __('leave.balances.cell', ['available' => LeaveDays::number($balance->available), 'balance' => LeaveDays::number($balance->balance)]),
        };
    }
}

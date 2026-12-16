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
 * (GrantLeaveYear): a school's first opening is this deliberate step (T21). Opening the screen writes nothing.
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
            $this->showSaved(__('leave.balances.granted', ['year' => $year]));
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
                ->format(fn (Staff $row): string => self::cell($this->pageBalances[$row->id][$type->id] ?? null));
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

        return view('leave::livewire.balances', [
            'table' => $table,
            'years' => array_combine(array_map('strval', $this->years()), array_map('strval', $this->years())),
            'mayGrant' => $this->may(LeavePermission::TYPES_MANAGE),
            'neverGranted' => ! LeaveYearOpening::query()->exists(),
            'currentYear' => app(LeavePolicies::class)->currentYear(),
        ])->title(__('leave.balances.title'));
    }

    /** The year shown: the one chosen when it is offered, else the current leave year. */
    private function shownYear(): int
    {
        $years = $this->years();

        return in_array((int) $this->year, $years, true) && preg_match('/^\d{4}$/', $this->year) === 1 ? (int) $this->year : app(LeavePolicies::class)->currentYear();
    }

    /** @return list<int> the current leave year and every year opened before, newest first */
    private function years(): array
    {
        $opened = LeaveYearOpening::query()->distinct()->get(['leave_year'])->map(fn (LeaveYearOpening $opening): int => $opening->leave_year)->all();
        $years = array_values(array_unique([app(LeavePolicies::class)->currentYear(), ...$opened]));
        rsort($years);

        return $years;
    }

    /** @return list<LeaveType> */
    private function types(): array
    {
        return $this->types ??= array_values(LeaveType::query()->whereNull('archived_at')->orderBy('position')->orderBy('name')->get()->all());
    }

    private static function cell(?LeaveBalance $balance): string
    {
        return match (true) {
            $balance === null || ! $balance->opened => __('leave.balances.not_granted'),
            default => __('leave.balances.cell', ['available' => LeaveDays::number($balance->available), 'balance' => LeaveDays::number($balance->balance)]),
        };
    }
}

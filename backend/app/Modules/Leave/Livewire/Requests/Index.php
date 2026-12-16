<?php

declare(strict_types=1);

namespace App\Modules\Leave\Livewire\Requests;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Queries\LeaveApprovalsQuery;
use App\Modules\Leave\Support\DeciderNames;
use App\Modules\Leave\Support\LeaveDays;
use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/leave/requests` (plan L5; leave.request.decide, checked on every request): the approvals inbox's leave page. Two
 * tabs: Waiting, the requests for this user to decide (never their own), the oldest first day first; Decided, the
 * others' approved and rejected requests, the newest decision first. Each row opens the request (Requests\Show), where
 * it is decided. The list itself writes nothing.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** The tabs, in order. */
    public const array TABS = ['waiting', 'decided'];

    #[Url]
    public string $tab = 'waiting';

    public function boot(): void
    {
        $this->requirePermission(LeavePermission::REQUEST_DECIDE);
    }

    /** @return Builder<LeaveRequest> */
    protected function query(): Builder
    {
        // Nobody signed in reads nothing (the route and boot() refuse them first).
        $access = AccessContext::current();
        if ($access === null) {
            return LeaveRequest::query()->whereKey([]);
        }
        // The Decided tab sorts on decided_at, set on every approved or rejected request (the table's CHECK).
        $query = $this->decided() ? LeaveApprovalsQuery::decided($access) : LeaveApprovalsQuery::waiting($access);

        return $query->with(['staff', 'type', 'decider']);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $clock = app(SchoolClock::class);
        $columns = [
            Column::make('staff_id', 'leave.requests.name')
                ->format(fn (LeaveRequest $row): string => $row->staff->name)
                ->link(fn (LeaveRequest $row): string => route('leave.requests.show', ['school' => $school, 'request' => $row])),
            Column::make('leave_type_id', 'leave.requests.type')->format(fn (LeaveRequest $row): string => $row->type->name),
            Column::make('from_date', 'leave.requests.dates')->sortable()->format(fn (LeaveRequest $row): string => LeaveDays::range($row->from_date, $row->to_date)),
            Column::make('days', 'leave.requests.days')->format(fn (LeaveRequest $row): string => LeaveDays::label($row->days)),
        ];

        if (! $this->decided()) {
            $columns[] = Column::make('submitted_at', 'leave.requests.asked_on')
                ->format(fn (LeaveRequest $row): string => $row->submitted_at === null ? '' : $clock->local($row->submitted_at)->format('j M Y'));

            return $columns;
        }

        $columns[] = Column::make('status', 'leave.requests.status')
            ->format(fn (LeaveRequest $row): string => __('leave.requests.status.'.$row->status->value))
            ->badge(fn (LeaveRequest $row): string => $row->status === LeaveRequestStatus::Approved ? 'good' : 'bad');
        $columns[] = Column::make('decided_by_user_id', 'leave.requests.decided_by')->format(fn (LeaveRequest $row): string => app(DeciderNames::class)->of($row->decider) ?? '');
        $columns[] = Column::make('decided_at', 'leave.requests.decided_on')->sortable()
            ->format(fn (LeaveRequest $row): string => $row->decided_at === null ? '' : $clock->local($row->decided_at)->format('j M Y'));

        return $columns;
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return $this->decided() ? ['decided_at', 'desc'] : ['from_date', 'asc'];
    }

    /** With nothing waiting: the inbox's words. */
    protected function emptyKey(): string
    {
        return $this->decided() ? 'leave.requests.nothing_decided' : 'ui.table.nothing_waiting';
    }

    public function render(): View
    {
        return view('leave::livewire.requests', [
            'table' => $this->table(),
            'tabs' => self::TABS,
            'tabLabels' => ['waiting' => __('leave.requests.tab.waiting'), 'decided' => __('leave.requests.tab.decided')],
            'current' => $this->decided() ? 'decided' : 'waiting',
        ])->title(__('leave.requests.title'));
    }

    private function decided(): bool
    {
        return $this->tab === 'decided';
    }
}

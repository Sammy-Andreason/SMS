<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Calendar;

use App\Modules\School\Actions\DeleteClosure;
use App\Modules\School\Actions\SaveClosure;
use App\Modules\School\Actions\SaveWeekdays;
use App\Modules\School\ClosedFor;
use App\Modules\School\ClosureKind;
use App\Modules\School\Models\SchoolClosure;
use App\Modules\School\Weekday;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/setup/calendar`: the school calendar, its managers' alone (school.calendar.manage: the route's, mount's and every
 * write's). The weekdays the school teaches as ticks (SaveWeekdays), and its holidays and breaks: a kit table, newest
 * first, whose name opens the closure in the form above it (`?edit=<id>`); the form adds a closure or saves the one
 * being edited (SaveClosure: its kind, and who is off, everyone or students only), and while editing offers Delete, confirmed (DeleteClosure). No kit row actions: the
 * screen is a form (its mount refuses), which the row-action walk cannot mount as a viewer.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithDataTable;

    /** Every method the screen writes through (ScreenPermissionsTest's form walk calls each with no arguments). */
    public const array SUBMITS = ['save', 'saveWeekdays', 'deleteClosure'];

    /** @var list<string> the ticked weekdays (Weekday values) */
    public array $weekdays = [];

    /** The closure being edited; null while the form adds one. */
    #[Locked]
    public ?string $closureId = null;

    public string $name = '';

    public string $kind = 'holiday';

    /** Who is off (a ClosedFor value): everyone unless the office says students only. */
    public string $closedFor = 'everyone';

    public string $firstDay = '';

    public string $lastDay = '';

    /** The closure a name link opened (`?edit=<id>`), read once at mount; empty when none. */
    #[Url(as: 'edit')]
    public string $editing = '';

    /** Whether the Delete of the closure being edited waits for its confirm. */
    public bool $confirmingDelete = false;

    public function mount(): void
    {
        $this->requirePermission(SaveClosure::PERMISSION);
        $this->weekdays = app(Settings::class)->list(SaveWeekdays::SETTING);

        if ($this->editing !== '') {
            $this->edit($this->editing);
        }
    }

    /** Opens one of the school's closures in the form (404 for any other id). */
    public function edit(string $closureId = ''): void
    {
        $this->requirePermission(SaveClosure::PERMISSION);
        $closure = $this->closure($closureId);

        $this->resetErrorBag();
        $this->confirmingDelete = false;
        $this->closureId = $closure->id;
        $this->name = $closure->name;
        $this->kind = $closure->kind->value;
        $this->closedFor = $closure->closed_for->value;
        $this->firstDay = $closure->first_day->toDateString();
        $this->lastDay = $closure->last_day->toDateString();
    }

    /** Asks to confirm the delete of the closure being edited (deleteClosure() does it). */
    public function askDelete(): void
    {
        $this->requirePermission(SaveClosure::PERMISSION);
        $this->confirmingDelete = $this->closureId !== null;
    }

    /** Deletes the closure being edited, once its delete was asked for. */
    public function deleteClosure(): void
    {
        $this->requirePermission(SaveClosure::PERMISSION);
        if ($this->closureId === null || ! $this->confirmingDelete) {
            return;
        }

        $closure = $this->closure($this->closureId);
        if ($this->attempt(fn () => app(DeleteClosure::class)->handle($closure))) {
            $this->cancelEdit();
            $this->showSaved(__('school.calendar.deleted', ['name' => $closure->name]));
        }
    }

    public function saveWeekdays(): void
    {
        $this->requirePermission(SaveClosure::PERMISSION);

        /** @var list<string> $days */
        $days = array_values(array_filter($this->weekdays, is_string(...)));
        if ($this->attempt(fn () => app(SaveWeekdays::class)->handle($days))) {
            $this->showSaved(__('school.calendar.weekdays_saved'));
        }
    }

    /** Adds the closure in the form, or saves the one being edited. */
    public function save(): void
    {
        $this->requirePermission(SaveClosure::PERMISSION);
        $closure = $this->closureId === null ? null : $this->closure($this->closureId);

        $saved = $this->handleFieldErrors(fn (): SchoolClosure => app(SaveClosure::class)->handle($closure, [
            'name' => $this->name, 'kind' => $this->kind, 'closed_for' => $this->closedFor, 'first_day' => $this->firstDay, 'last_day' => $this->lastDay,
        ]));

        if ($saved !== null) {
            $this->cancelEdit();
            $this->showSaved(__('school.calendar.saved', ['name' => $saved->name]));
        }
    }

    /** Empties the form, back to adding a closure. */
    public function cancelEdit(): void
    {
        $this->closureId = null;
        $this->editing = '';
        $this->confirmingDelete = false;
        $this->name = '';
        $this->kind = ClosureKind::Holiday->value;
        $this->closedFor = ClosedFor::Everyone->value;
        $this->firstDay = '';
        $this->lastDay = '';
        $this->resetErrorBag(['name', 'kind', 'closedFor', 'firstDay', 'lastDay']);
    }

    /** @return Builder<SchoolClosure> */
    protected function query(): Builder
    {
        return SchoolClosure::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('name', 'school.calendar.name')->searchable()
                ->link(fn (SchoolClosure $row): string => route('school.setup.calendar', ['school' => $school, 'edit' => $row->id])),
            Column::make('kind', 'school.calendar.kind')
                ->format(fn (SchoolClosure $row): string => (string) __('school.calendar.kind.'.$row->kind->value)),
            Column::make('closed_for', 'school.calendar.closed_for')
                ->format(fn (SchoolClosure $row): string => (string) __('school.calendar.closed_for.'.$row->closed_for->value)),
            Column::date('first_day', 'school.calendar.first_day')->sortable(),
            Column::date('last_day', 'school.calendar.last_day')->sortable(),
        ];
    }

    /**
     * Newest first: the latest first day at the top.
     *
     * @return array{string, 'asc'|'desc'}
     */
    protected function defaultSort(): array
    {
        return ['first_day', 'desc'];
    }

    private function closure(string $closureId): SchoolClosure
    {
        return SchoolClosure::query()->whereKey(Str::isUuid($closureId) ? $closureId : null)->firstOrFail();
    }

    public function render(): View
    {
        $weekdays = [];
        foreach (Weekday::cases() as $day) {
            $weekdays[$day->value] = (string) __('school.calendar.weekday.'.$day->value);
        }
        $kinds = [];
        foreach (ClosureKind::cases() as $kind) {
            $kinds[$kind->value] = (string) __('school.calendar.kind.'.$kind->value);
        }

        $closedFor = [];
        foreach (ClosedFor::cases() as $who) {
            $closedFor[$who->value] = (string) __('school.calendar.closed_for.'.$who->value);
        }

        return view('school::livewire.calendar', [
            'table' => $this->table(),
            'weekdayOptions' => $weekdays,
            'kindOptions' => $kinds,
            'closedForOptions' => $closedFor,
        ])->title(__('school.setup.tabs.calendar'));
    }
}

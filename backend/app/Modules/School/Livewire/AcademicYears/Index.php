<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\AcademicYears;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Actions\MakeYearCurrent;
use App\Modules\School\Actions\ReopenYear;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** `/setup/years`: the school's academic years, newest first, with Make current and (admin only) Reopen. */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<AcademicYear> */
    protected function query(): Builder
    {
        return AcademicYear::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $canEdit = $this->may('school.year.manage');

        return [
            Column::make('name', 'school.setup.years.name')->sortable()->searchable()
                ->link(fn (AcademicYear $row): ?string => $canEdit ? route('school.setup.years.edit', ['school' => $school, 'year' => $row]) : null),
            Column::make('starts_on', 'school.setup.years.starts_on')->sortable()
                ->format(fn (AcademicYear $row): string => $row->starts_on->format('j M Y')),
            Column::make('ends_on', 'school.setup.years.ends_on')->sortable()
                ->format(fn (AcademicYear $row): string => $row->ends_on->format('j M Y')),
            Column::make('status', 'school.setup.status.label')
                ->format(fn (AcademicYear $row): string => __('school.setup.years.status.'.$row->status->value))
                ->badge(fn (AcademicYear $row): string => match ($row->status) {
                    AcademicYearStatus::Current => 'good',
                    AcademicYearStatus::Upcoming => 'info',
                    AcademicYearStatus::Closed => 'mute',
                }),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['starts_on', 'desc'];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        // ReopenYear's own answer, looked up at most once per call of rowActions(): the kit calls it afresh to
        // authorise an action and again to render after it ran, so a reopen never leaves a stale button behind.
        $reopenable = false;
        $isReopenable = function (AcademicYear $row) use (&$reopenable): bool {
            if ($reopenable === false) {
                $reopenable = ReopenYear::reopenableId();
            }

            return $row->id === $reopenable;
        };

        return [
            RowAction::make('make_current', 'school.setup.years.make_current')
                ->permission('school.year.manage')
                ->confirm('school.setup.years.make_current_confirm')
                ->visible(fn (AcademicYear $row): bool => $row->status === AcademicYearStatus::Upcoming)
                ->handle(fn (AcademicYear $row) => app(MakeYearCurrent::class)->handle($row)),
            RowAction::make('reopen', 'school.setup.years.reopen')
                ->permission('school.year.reopen')
                ->confirm('school.setup.years.reopen_confirm')
                ->tone('danger')
                ->visible($isReopenable)
                ->handle(fn (AcademicYear $row) => app(ReopenYear::class)->handle($row)),
        ];
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();

        return view('school::livewire.setup-list', [
            'tab' => 'years',
            'table' => $this->table(),
            'addUrl' => $this->may('school.year.manage') ? route('school.setup.years.create', ['school' => $school]) : null,
            'addLabel' => 'school.setup.years.add',
        ]);
    }
}

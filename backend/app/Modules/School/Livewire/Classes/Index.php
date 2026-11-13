<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Classes;

use App\Modules\School\Actions\ArchiveClass;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/** `/setup/classes`: the school's permanent classes in display order, with Subjects and Archive. */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<SchoolClass> */
    protected function query(): Builder
    {
        return SchoolClass::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $canEdit = $this->may('school.class.manage');
        $canAssign = $this->may('school.subject.manage');

        return [
            Column::make('position', 'school.setup.classes.position')->sortable(),
            Column::make('name', 'school.setup.classes.name')->sortable()->searchable()
                ->link(fn (SchoolClass $row): ?string => $canEdit ? route('school.setup.classes.edit', ['school' => $school, 'class' => $row]) : null),
            Column::make('subjects', 'school.setup.classes.subjects')
                ->format(fn (SchoolClass $row): string => __('school.setup.classes.subjects_link'))
                ->link(fn (SchoolClass $row): ?string => $canAssign ? route('school.setup.class-subjects', ['school' => $school, 'class' => $row]) : null),
            Column::make('archived_at', 'school.setup.status.label')
                ->format(fn (SchoolClass $row): string => __($row->archived_at === null ? 'school.setup.status.active' : 'school.setup.status.archived'))
                ->badge(fn (SchoolClass $row): string => $row->archived_at === null ? 'good' : 'mute'),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'status',
                'school.setup.status.label',
                fn (): array => ['active' => 'school.setup.status.active', 'archived' => 'school.setup.status.archived'],
                fn (Builder $query, string $value) => $value === 'active' ? $query->whereNull('archived_at') : $query->whereNotNull('archived_at'),
            ),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('archive', 'school.setup.classes.archive')
                ->permission('school.class.manage')
                ->confirm('school.setup.classes.archive_confirm')
                ->tone('danger')
                ->visible(fn (SchoolClass $row): bool => $row->archived_at === null)
                ->handle(fn (SchoolClass $row) => app(ArchiveClass::class)->handle($row)),
        ];
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();

        return view('school::livewire.setup-list', [
            'tab' => 'classes',
            'table' => $this->table(),
            'addUrl' => $this->may('school.class.manage') ? route('school.setup.classes.create', ['school' => $school]) : null,
            'addLabel' => 'school.setup.classes.add',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Subjects;

use App\Modules\School\Actions\ArchiveSubject;
use App\Modules\School\Actions\RestoreSubject;
use App\Modules\School\Models\Subject;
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

/** `/setup/subjects`: the school's subjects, with Archive and (on an archived row) Restore. Which classes take each is set per class. */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<Subject> */
    protected function query(): Builder
    {
        return Subject::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $canEdit = $this->may('school.subject.manage');

        return [
            Column::make('name', 'school.setup.subjects.name')->sortable()->searchable()
                ->link(fn (Subject $row): ?string => $canEdit ? route('school.setup.subjects.edit', ['school' => $school, 'subject' => $row]) : null),
            // Nullable, so searchable but not sortable (cursor paging needs NOT NULL sort columns).
            Column::make('code', 'school.setup.subjects.code')->searchable(),
            Column::archivedStatus('school.setup.status.label', 'school.setup.status.active', 'school.setup.status.archived'),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::archived('school.setup.status.label', 'school.setup.status.active', 'school.setup.status.archived'),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('archive', 'school.setup.subjects.archive')
                ->permission('school.subject.manage')
                ->confirm('school.setup.subjects.archive_confirm')
                ->tone('danger')
                ->visible(fn (Subject $row): bool => $row->archived_at === null)
                ->handle(fn (Subject $row) => app(ArchiveSubject::class)->handle($row)),
            RowAction::make('restore', 'school.setup.subjects.restore')
                ->permission('school.subject.manage')
                ->confirm('school.setup.subjects.restore_confirm')
                ->visible(fn (Subject $row): bool => $row->archived_at !== null)
                ->handle(fn (Subject $row) => app(RestoreSubject::class)->handle($row)),
        ];
    }

    public function render(): View
    {
        return view('school::livewire.setup-list', [
            'tab' => 'subjects',
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor('school.subject.manage', 'school.setup.subjects.create'),
            'addLabel' => 'school.setup.subjects.add',
        ])->title(__('school.setup.tabs.subjects'));
    }
}

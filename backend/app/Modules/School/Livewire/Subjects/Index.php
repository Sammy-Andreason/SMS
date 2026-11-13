<?php

declare(strict_types=1);

namespace App\Modules\School\Livewire\Subjects;

use App\Modules\School\Actions\ArchiveSubject;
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

/** `/setup/subjects`: the school's subjects, with Archive. Which classes take each is set per class. */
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
            Column::make('archived_at', 'school.setup.status.label')
                ->format(fn (Subject $row): string => __($row->archived_at === null ? 'school.setup.status.active' : 'school.setup.status.archived'))
                ->badge(fn (Subject $row): string => $row->archived_at === null ? 'good' : 'mute'),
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
            RowAction::make('archive', 'school.setup.subjects.archive')
                ->permission('school.subject.manage')
                ->confirm('school.setup.subjects.archive_confirm')
                ->tone('danger')
                ->visible(fn (Subject $row): bool => $row->archived_at === null)
                ->handle(fn (Subject $row) => app(ArchiveSubject::class)->handle($row)),
        ];
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();

        return view('school::livewire.setup-list', [
            'tab' => 'subjects',
            'table' => $this->table(),
            'addUrl' => $this->may('school.subject.manage') ? route('school.setup.subjects.create', ['school' => $school]) : null,
            'addLabel' => 'school.setup.subjects.add',
        ]);
    }
}

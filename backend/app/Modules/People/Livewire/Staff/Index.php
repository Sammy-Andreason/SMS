<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Staff;

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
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

/**
 * `/staff`: the school's staff with their contacts and roles; active staff unless the status filter says
 * otherwise. Archive asks for a reason, which goes on the audit event. Nothing here says whether a person can sign
 * in, or is known to any other school.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    public function mount(): void
    {
        if (! array_key_exists('status', $this->filterValues) && ! array_key_exists('role', $this->filterValues)) {
            $this->filterValues['status'] = 'active';
        }
    }

    /** @return Builder<Staff> */
    protected function query(): Builder
    {
        return Staff::query()->with('roles');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        $canEdit = $this->may('people.staff.manage');

        return [
            Column::make('name', 'people.staff.name')->sortable()->searchable()
                ->link(fn (Staff $row): ?string => $canEdit ? route('people.staff.edit', ['school' => $school, 'staff' => $row]) : null),
            // staff_no, email and phone are nullable: searchable, not sortable (cursor paging needs NOT NULL).
            Column::make('staff_no', 'people.staff.staff_no')->searchable(),
            Column::make('email', 'people.staff.email')->searchable(),
            Column::make('phone', 'people.staff.phone')->searchable(),
            Column::make('roles', 'people.staff.roles')
                ->format(fn (Staff $row): string => implode(', ', array_map(
                    fn (Role $role): string => __('role.'.$role->value),
                    array_values(array_filter(Role::staff(), fn (Role $role): bool => $row->roles->contains('role', $role))),
                ))),
            Column::make('archived_at', 'people.staff.status')
                ->format(fn (Staff $row): string => __($row->archived_at === null ? 'people.staff.active' : 'people.staff.archived'))
                ->badge(fn (Staff $row): string => $row->archived_at === null ? 'good' : 'mute'),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        $roles = [];
        foreach (Role::staff() as $role) {
            $roles[$role->value] = 'role.'.$role->value;
        }

        return [
            SelectFilter::make(
                'role',
                'people.staff.roles',
                fn (): array => $roles,
                fn (Builder $query, string $value) => $query->whereHas('roles', fn (Builder $roles) => $roles->where('role', $value)),
            ),
            SelectFilter::make(
                'status',
                'people.staff.status',
                fn (): array => ['active' => 'people.staff.active', 'archived' => 'people.staff.archived'],
                fn (Builder $query, string $value) => $value === 'active' ? $query->whereNull('archived_at') : $query->whereNotNull('archived_at'),
            ),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('archive', 'people.staff.archive')
                ->permission('people.staff.manage')
                ->confirm('people.staff.archive_confirm', reason: true)
                ->tone('danger')
                ->visible(fn (Staff $row): bool => $row->archived_at === null)
                ->handle(fn (Staff $row, ?string $reason) => app(ArchiveStaff::class)->handle($row, $reason)),
        ];
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();

        return view('people::livewire.staff-index', [
            'table' => $this->table(),
            'addUrl' => $this->may('people.staff.manage') ? route('people.staff.create', ['school' => $school]) : null,
        ]);
    }
}

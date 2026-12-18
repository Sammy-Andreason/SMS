<?php

declare(strict_types=1);

namespace App\Modules\People\Livewire\Staff;

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\RestoreStaff;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/staff`: the school's staff with their contacts and roles; active staff unless the status filter says
 * otherwise. Archive and Restore (on an archived row, O17) ask for a reason, which goes on the audit event. Nothing here says whether a person can sign
 * in, or is known to any other school.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    /** @var Collection<int, SchoolRole>|null the school's roles, read once per request (private: never kept between requests) */
    private ?Collection $schoolRoles = null;

    /** @return Builder<Staff> */
    protected function query(): Builder
    {
        return Staff::query()->with('roles.schoolRole');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();
        // Where each role comes in the form's order, so every row lists its roles the same way.
        $position = $this->schoolRoles()->values()->mapWithKeys(fn (SchoolRole $role, int $at): array => [$role->id => $at])->all();

        return [
            Column::make('name', 'people.staff.name')->sortable()->searchable()
                // The staff page, for every viewer; it carries Edit for a manager (P2).
                ->link(fn (Staff $row): string => route('people.staff.show', ['school' => $school, 'staff' => $row])),
            // staff_no, email and phone are nullable: searchable, not sortable (cursor paging needs NOT NULL).
            Column::make('staff_no', 'people.staff.staff_no')->searchable(),
            Column::make('email', 'people.staff.email')->searchable(),
            Column::make('phone', 'people.staff.phone')->searchable(),
            Column::make('roles', 'people.staff.roles')
                ->format(fn (Staff $row): string => $row->roles
                    ->sortBy(fn (StaffRole $held): int => $position[$held->role_id] ?? PHP_INT_MAX)
                    ->map(fn (StaffRole $held): string => $held->schoolRole->name ?? '')
                    ->implode(', ')),
            Column::archivedStatus('people.staff.status', 'people.staff.active', 'people.staff.archived'),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        // The school's roles by name: the school's own text, shown as it is.
        $roles = $this->schoolRoles()->mapWithKeys(fn (SchoolRole $role): array => [$role->id => $role->name])->all();

        return [
            SelectFilter::make(
                'role',
                'people.staff.roles',
                fn (): array => $roles,
                fn (Builder $query, string $value) => $query->whereHas('roles', fn (Builder $roles) => $roles->where('role_id', $value)),
            )->literalLabels(),
            SelectFilter::archived('people.staff.status', 'people.staff.active', 'people.staff.archived')->default('active'),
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
                // Owner decision O19: archiving your own record is allowed (the last-admin rule still applies),
                // after a warning; your access here ends with it, so you leave for the school chooser.
                ->warning(fn (Staff $row): ?string => $row->id === $this->ownStaffId() ? (string) __('people.staff.archive_own_warning') : null)
                ->handle(function (Staff $row, ?string $reason): void {
                    $own = $row->id === $this->ownStaffId();

                    app(ArchiveStaff::class)->handle($row, $reason);

                    if ($own) {
                        $this->redirectRoute('schools');
                    }
                })
                // Archiving and restoring say so (browser test M11).
                ->done('ui.table.archived'),
            RowAction::make('restore', 'people.staff.restore')
                ->permission('people.staff.manage')
                ->confirm('people.staff.restore_confirm', reason: true)
                ->visible(fn (Staff $row): bool => $row->archived_at !== null)
                // Owner decision D30 (review M10): back after a year or more to the moment, their old leave lapses
                // (Leave's LapseLeaveOnReturn, on StaffRestored), so the confirm says so first.
                ->warning(fn (Staff $row): ?string => $row->archived_at !== null && ! $row->archived_at->greaterThan(CarbonImmutable::now()->subYear()) ? (string) __('people.staff.restore_leave_warning') : null)
                ->handle(fn (Staff $row, ?string $reason) => app(RestoreStaff::class)->handle($row, $reason))
                ->done('ui.table.restored'),
        ];
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', [
            'eyebrow' => 'people.staff.eyebrow',
            'title' => 'people.staff.title',
            'subtitle' => 'people.staff.subtitle',
            'table' => $this->table(),
            'addUrl' => $this->addUrlFor('people.staff.manage', 'people.staff.create'),
            'addLabel' => 'people.staff.add',
        ])->title(__('people.staff.title'));
    }

    /** @return Collection<int, SchoolRole> */
    private function schoolRoles(): Collection
    {
        return $this->schoolRoles ??= app(SchoolRoles::class)->all();
    }
}

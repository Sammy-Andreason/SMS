<?php

declare(strict_types=1);

namespace App\Platform\Owner\Livewire;

use App\Platform\Owner\Actions\SetSchoolActive;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Owner\OwnerUsage;
use App\Platform\Owner\SupportGrantsActive;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/owner`: every school with its name, address and whether it is active, its usage counts (OwnerUsage: counts
 * only, never a record), Deactivate / Activate behind a confirm, and "Open school" while the school has granted
 * support access (SupportGrantsActive). No school is current here; the owner reaches a school's data only through
 * that link, under a grant, as support.
 */
#[Layout('owner::layouts.owner')]
class Schools extends Component
{
    use WithDataTable;

    /** @var array<string, array{students: int, staff: int, active_users: int}>|null this request's counts */
    private ?array $usage = null;

    /** @var array<string, Carbon>|null this request's active grants, by school id */
    private ?array $grants = null;

    public function mount(): void
    {
        abort_unless(EnsurePlatformOwner::isOwner(), 403);
    }

    protected function may(string $permission): bool
    {
        return $permission === EnsurePlatformOwner::ABILITY && EnsurePlatformOwner::isOwner();
    }

    /** @return Builder<School> */
    protected function query(): Builder
    {
        return School::query();
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::make('name', 'owner.schools.name')->sortable()->searchable(),
            Column::make('slug', 'owner.schools.slug')->sortable()->searchable(),
            Column::make('is_active', 'owner.schools.status')
                ->format(fn (School $row): string => __($row->is_active ? 'owner.schools.active' : 'owner.schools.inactive'))
                ->badge(fn (School $row): string => $row->is_active ? 'good' : 'mute'),
            Column::make('students', 'owner.schools.students')->format(fn (School $row): string => (string) $this->usageOf($row)['students']),
            Column::make('staff', 'owner.schools.staff')->format(fn (School $row): string => (string) $this->usageOf($row)['staff']),
            Column::make('active_users', 'owner.schools.active_users')->format(fn (School $row): string => (string) $this->usageOf($row)['active_users']),
            Column::make('support', 'owner.schools.support')
                ->format(fn (School $row): string => isset($this->grants()[$row->id]) ? (string) __('owner.schools.open') : '')
                ->link(fn (School $row): ?string => isset($this->grants()[$row->id]) ? route('school.home', ['school' => $row]) : null),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        return [
            SelectFilter::make(
                'status',
                'owner.schools.status',
                fn (): array => ['active' => 'owner.schools.active', 'inactive' => 'owner.schools.inactive'],
                fn (Builder $query, string $value) => $query->where('is_active', $value === 'active'),
            ),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('deactivate', 'owner.schools.deactivate')
                ->permission(EnsurePlatformOwner::ABILITY)
                ->confirm('owner.schools.deactivate_confirm')
                ->tone('danger')
                ->visible(fn (School $row): bool => $row->is_active)
                ->handle(fn (School $row) => app(SetSchoolActive::class)->handle($row, false)),
            RowAction::make('activate', 'owner.schools.activate')
                ->permission(EnsurePlatformOwner::ABILITY)
                ->confirm('owner.schools.activate_confirm')
                ->visible(fn (School $row): bool => ! $row->is_active)
                ->handle(fn (School $row) => app(SetSchoolActive::class)->handle($row, true)),
        ];
    }

    /** @return array{students: int, staff: int, active_users: int} */
    private function usageOf(School $school): array
    {
        $this->usage ??= app(OwnerUsage::class)->all();

        return $this->usage[$school->id] ?? ['students' => 0, 'staff' => 0, 'active_users' => 0];
    }

    /** @return array<string, Carbon> */
    private function grants(): array
    {
        return $this->grants ??= app(SupportGrantsActive::class)->all();
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', [
            'eyebrow' => 'owner.eyebrow',
            'title' => 'owner.schools.title',
            'subtitle' => 'owner.schools.subtitle',
            'table' => $this->table(),
            'addUrl' => route('owner.schools.create'),
            'addLabel' => 'owner.schools.add',
        ])->title(__('owner.schools.title'));
    }
}
